import base64
import importlib.util
import hashlib
import io
import json
import os
import tarfile
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch


spec = importlib.util.spec_from_file_location("fork_updater", Path(__file__).with_name("updater.py"))
updater = importlib.util.module_from_spec(spec)
spec.loader.exec_module(updater)

signing_spec = importlib.util.spec_from_file_location(
    "fork_signing", Path(__file__).resolve().parent.parent / "signing" / "ed25519.py")
signing = importlib.util.module_from_spec(signing_spec)
signing_spec.loader.exec_module(signing)


def release_fixture(tag):
    assets, downloads, expected_tags, manifest_lines = [], [], [], []
    for service in updater.SERVICES:
        name = f"featherpanel-{service}-linux-amd64-{tag}.tar.gz"
        image = f"ghcr.io/juli22292/featherpanel-{service}:{tag}"
        expected_tags.append(image)
        manifest = json.dumps([{"RepoTags": [image]}]).encode()
        data = io.BytesIO()
        with tarfile.open(fileobj=data, mode="w:gz") as archive:
            entry = tarfile.TarInfo("manifest.json")
            entry.size = len(manifest)
            archive.addfile(entry, io.BytesIO(manifest))
        contents = data.getvalue()
        digest = hashlib.sha256(contents).hexdigest()
        assets.append({"name": name, "state": "uploaded", "size": len(contents), "digest": "sha256:" + digest})
        downloads.append(contents)
        manifest_lines.append(f"{digest}  {name}\n")
    return assets, downloads, expected_tags, "".join(sorted(manifest_lines, key=lambda l: l.split()[1])).encode()


class ForkUpdaterTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        root = Path(self.temp.name)
        compose = root / "docker-compose.yml"
        compose.write_text("services: {}\n")
        env = root / "panel.env"
        env.write_text("MARIADB_PASSWORD=keep-me\nFEATHERPANEL_IMAGE_TAG=v1.4.2\n")
        os.chmod(env, 0o600)
        token = root / "token"
        token.write_text("secret\n")
        self.instance = updater.Updater({
            "repository": updater.REPOSITORY,
            "project": "featherpanel",
            "compose_file": str(compose),
            "env_file": str(env),
            "backup_root": str(root / "backups"),
            "token_file": str(token),
            "bind_host": "127.0.0.1",
        })

    def test_latest_release_uses_highest_stable_semantic_version(self):
        releases = [
            {"tag_name": "v1.4.3", "draft": False, "prerelease": False},
            {"tag_name": "v2.0.0", "draft": True},
            {"tag_name": "v1.4.4", "prerelease": True},
            {"tag_name": "v1.4.2"},
            {"tag_name": "v1.4.3.1"},
            {"tag_name": "v1.4.3.2", "prerelease": True},
        ]
        with patch.object(updater.urllib.request, "urlopen", return_value=io.BytesIO(json.dumps(releases).encode())):
            self.assertEqual(self.instance.latest_release(), "v1.4.3.1")

    def test_installed_version_reads_current_and_legacy_backend_layouts(self):
        with patch.object(updater, "run", return_value="define('APP_VERSION', 'v1.5.6');") as run:
            self.assertEqual(self.instance.installed_version(), "v1.5.6")
            run.assert_called_once_with(
                ["docker", "exec", "featherpanel_backend", "cat", "/var/www/html/boot/constants.php"]
            )

        legacy_files = [RuntimeError("Missing boot/constants.php"), "define('APP_VERSION', 'v1.4.3.1');"]
        with patch.object(updater, "run", side_effect=legacy_files) as run:
            self.assertEqual(self.instance.installed_version(), "v1.4.3.1")
            run.assert_called_with(
                ["docker", "exec", "featherpanel_backend", "cat", "/var/www/html/public/index.php"]
            )

    def test_three_and_four_part_versions_sort_numerically(self):
        self.assertLess(updater.version_parts("v1.4.3"), updater.version_parts("v1.4.3.1"))
        self.assertLess(updater.version_parts("v1.4.3.9"), updater.version_parts("v1.4.3.10"))
        self.assertEqual(updater.version_parts("v1.4.3"), updater.version_parts("v1.4.3.0"))
        with self.assertRaises(ValueError):
            updater.version_parts("v1.4.3.1.1")

    def test_compose_must_use_all_four_fork_images(self):
        expected = "\n".join(
            f"ghcr.io/juli22292/featherpanel-{service}:v1.4.3" for service in updater.SERVICES
        )
        with patch.object(updater, "run", return_value=expected):
            self.instance.check_compose_images("v1.4.3", {})
        with patch.object(updater, "run", return_value=expected + "\nghcr.io/mythicalltd/featherpanel-backend:latest"):
            with self.assertRaisesRegex(RuntimeError, "four published images"):
                self.instance.check_compose_images("v1.4.3", {})

    def test_update_backs_up_before_recreating_application_containers(self):
        events = []

        def record_run(command, **_kwargs):
            events.append(command)
            if command[:2] == ["docker", "inspect"]:
                return "ghcr.io/juli22292/featherpanel-backend:v1.4.3"
            return ""

        with patch.object(updater, "run", side_effect=record_run):
            with patch.object(self.instance, "installed_version", return_value="v1.4.3"):
                with patch.object(self.instance, "latest_release", return_value="v1.4.3.1"):
                    with patch.object(self.instance, "check_compose_images"):
                        with patch.object(self.instance, "backup", side_effect=lambda _current: events.append("backup") or Path("/backup")):
                            with patch.object(self.instance, "set_image_tag", side_effect=lambda _tag: events.append("tag")):
                                with patch.object(self.instance, "wait_until_healthy"):
                                    self.instance.update()

        pull = next(index for index, event in enumerate(events) if isinstance(event, list) and "pull" in event)
        up = next(index for index, event in enumerate(events) if isinstance(event, list) and "up" in event)
        self.assertLess(pull, events.index("backup"))
        self.assertLess(events.index("backup"), events.index("tag"))
        self.assertLess(events.index("tag"), up)
        self.assertIn("--no-deps", events[up])
        self.assertNotIn("down", events[up])

    def test_update_refuses_an_official_running_image(self):
        with patch.object(updater, "run", return_value="ghcr.io/mythicalltd/featherpanel-backend:v1.4.2"):
            with patch.object(self.instance, "backup") as backup:
                with self.assertRaisesRegex(RuntimeError, "not a published image from this fork"):
                    self.instance.update()
                backup.assert_not_called()

    def test_history_only_offers_an_unrestored_backup_for_the_installed_version(self):
        self.instance.backup_root.mkdir()
        backup = self.instance.backup_root / ("a" * 32)
        backup.mkdir()
        (backup / "manifest.json").write_text("{}")
        entry = self.instance.new_record("update", "v1.5.6.9", "v1.5.7")
        entry.update(backup=backup.name, result="success")
        self.instance.store_record(entry)
        with patch.object(self.instance, "installed_version", return_value="v1.5.7"):
            history = self.instance.history()
            self.assertEqual(history["restore"], {"id": entry["id"], "version": "v1.5.6.9"})
            self.assertNotIn("backup", history["entries"][0])
            restored = self.instance.new_record("restore", "v1.5.7", "v1.5.6.9")
            restored.update(source=entry["id"], result="success")
            self.instance.store_record(restored)
            self.assertIsNone(self.instance.history()["restore"])
        with patch.object(self.instance, "installed_version", return_value="v1.5.8"):
            self.assertIsNone(self.instance.history()["restore"])

    def test_snapshot_validates_database_volume_names_and_file_hashes(self):
        self.instance.backup_root.mkdir()
        backup = self.instance.backup_root / ("b" * 32)
        backup.mkdir()
        database = backup / "database.sql"
        database.write_text("fixture")
        self.instance.write_json(backup / "manifest.json", {
            "version": "v1.5.6.9", "database": "example",
            "files": {"database.sql": self.instance.file_digest(database)},
        })
        entry = {"backup": backup.name, "from": "v1.5.6.9"}
        with patch.object(self.instance, "database_name", return_value="example"):
            self.assertEqual(self.instance.validate_snapshot(entry, {}), backup)
            with self.assertRaisesRegex(RuntimeError, "volume"):
                self.instance.validate_snapshot(entry, {"featherpanel_storage": backup})
            database.write_text("changed")
            with self.assertRaisesRegex(RuntimeError, "integrity"):
                self.instance.validate_snapshot(entry, {})

    def test_release_archives_load_only_the_declared_fork_images(self):
        self.instance.backup_root.mkdir()
        tag = "v1.5.6"
        assets = []
        downloads = []
        expected_tags = []
        for service in updater.SERVICES:
            name = f"featherpanel-{service}-linux-amd64-{tag}.tar.gz"
            image = f"ghcr.io/juli22292/featherpanel-{service}:{tag}"
            expected_tags.append(image)
            manifest = json.dumps([{"RepoTags": [image]}]).encode()
            data = io.BytesIO()
            with tarfile.open(fileobj=data, mode="w:gz") as archive:
                entry = tarfile.TarInfo("manifest.json")
                entry.size = len(manifest)
                archive.addfile(entry, io.BytesIO(manifest))
            contents = data.getvalue()
            assets.append({"name": name, "state": "uploaded", "size": len(contents),
                           "digest": "sha256:" + hashlib.sha256(contents).hexdigest()})
            downloads.append(io.BytesIO(contents))
        release = {"tag_name": tag, "draft": False, "prerelease": False, "assets": assets}
        responses = [io.BytesIO(json.dumps(release).encode()), *downloads]
        with patch.object(updater, "RELEASE_PUBLIC_KEY", ""), \
                patch.object(updater.platform, "machine", return_value="x86_64"):
            with patch.object(updater.urllib.request, "urlopen", side_effect=responses):
                with patch.object(updater, "run") as run:
                    self.instance.load_release_images(tag)
                    commands = [call.args[0] for call in run.call_args_list]
                    self.assertEqual([cmd[3] for cmd in commands if cmd[1:3] == ["image", "inspect"]], expected_tags)
                    self.assertEqual(sum(cmd[1] == "load" for cmd in commands), len(expected_tags))
        self.assertEqual(list(self.instance.backup_root.iterdir()), [])

    def signed_release(self, tag, seed, manifest_override=None):
        assets, downloads, expected_tags, manifest = release_fixture(tag)
        manifest = manifest_override if manifest_override is not None else manifest
        signature = base64.b64encode(signing.sign(seed, manifest))
        assets += [{"name": "SHA256SUMS", "state": "uploaded", "size": len(manifest)},
                   {"name": "SHA256SUMS.sig", "state": "uploaded", "size": len(signature)}]
        release = {"tag_name": tag, "draft": False, "prerelease": False, "assets": assets}
        responses = [io.BytesIO(json.dumps(release).encode()), io.BytesIO(manifest), io.BytesIO(signature),
                     *[io.BytesIO(item) for item in downloads]]
        return responses, expected_tags

    def test_signed_release_is_installed_when_the_signature_matches(self):
        self.instance.backup_root.mkdir()
        seed = bytes(range(32))
        responses, expected_tags = self.signed_release("v1.5.7.8", seed)
        with patch.object(updater, "RELEASE_PUBLIC_KEY", signing.public_key(seed).hex()), \
                patch.object(updater.platform, "machine", return_value="x86_64"), \
                patch.object(updater.urllib.request, "urlopen", side_effect=responses), \
                patch.object(updater, "run") as run:
            self.instance.load_release_images("v1.5.7.8")
            loaded = [call.args[0][3] for call in run.call_args_list if call.args[0][1:3] == ["image", "inspect"]]
            self.assertEqual(loaded, expected_tags)

    def test_release_signed_with_another_key_is_refused(self):
        self.instance.backup_root.mkdir()
        responses, _ = self.signed_release("v1.5.7.8", bytes(32))
        with patch.object(updater, "RELEASE_PUBLIC_KEY", signing.public_key(bytes(range(32))).hex()), \
                patch.object(updater.platform, "machine", return_value="x86_64"), \
                patch.object(updater.urllib.request, "urlopen", side_effect=responses), \
                patch.object(updater, "run") as run:
            with self.assertRaisesRegex(RuntimeError, "signature does not match"):
                self.instance.load_release_images("v1.5.7.8")
            run.assert_not_called()

    def test_signed_manifest_must_list_the_published_archives(self):
        self.instance.backup_root.mkdir()
        seed = bytes(range(32))
        other = ("0" * 64 + "  featherpanel-backend-linux-amd64-v1.5.7.8.tar.gz\n").encode()
        responses, _ = self.signed_release("v1.5.7.8", seed, manifest_override=other)
        with patch.object(updater, "RELEASE_PUBLIC_KEY", signing.public_key(seed).hex()), \
                patch.object(updater.platform, "machine", return_value="x86_64"), \
                patch.object(updater.urllib.request, "urlopen", side_effect=responses), \
                patch.object(updater, "run") as run:
            with self.assertRaisesRegex(RuntimeError, "does not match the published archive"):
                self.instance.load_release_images("v1.5.7.8")
            run.assert_not_called()

    def test_unsigned_release_is_refused_once_a_key_is_configured(self):
        self.instance.backup_root.mkdir()
        assets, _, _, _ = release_fixture("v1.5.7.8")
        release = {"tag_name": "v1.5.7.8", "draft": False, "prerelease": False, "assets": assets}
        with patch.object(updater, "RELEASE_PUBLIC_KEY", signing.public_key(bytes(range(32))).hex()), \
                patch.object(updater.platform, "machine", return_value="x86_64"), \
                patch.object(updater.urllib.request, "urlopen", return_value=io.BytesIO(json.dumps(release).encode())):
            with self.assertRaisesRegex(RuntimeError, "not signed"):
                self.instance.load_release_images("v1.5.7.8")

    def test_inline_verifier_matches_the_signing_module_and_rfc8032(self):
        seed = bytes.fromhex("9d61b19deffd5a60ba844af492ec2cc44449c5697b326919703bac031cae7f60")
        public = signing.public_key(seed)
        self.assertEqual(public.hex(), "d75a980182b10ab7d54bfed3c964073a0ee172f3daa62325af021a68f707511a")
        signature = signing.sign(seed, b"")
        self.assertTrue(signature.hex().startswith("e5564300c360ac729086e2cc806e828a84877f1eb8e5d974d873e065224901555fb8821590a33bacc61e39701cf9b46bd25bf5f0595bbe24655141438e7a100b"))
        self.assertTrue(updater.ed25519_verify(public, b"", signature))
        self.assertFalse(updater.ed25519_verify(public, b"x", signature))
        self.assertFalse(updater.ed25519_verify(public, b"", signature[:63] + bytes([signature[63] ^ 1])))

    def test_release_public_key_is_configured(self):
        self.assertRegex(updater.RELEASE_PUBLIC_KEY, r"^[0-9a-f]{64}$")

    def test_corrupted_release_download_fails_the_hash_check(self):
        with patch.object(updater.urllib.request, "urlopen", return_value=io.BytesIO(b"wrong")):
            with self.assertRaisesRegex(RuntimeError, "published size and SHA-256"):
                self.instance.download_image("https://github.com/test", self.instance.backup_root.parent / "archive",
                                             5, "sha256:" + hashlib.sha256(b"right").hexdigest())

    def test_tag_update_preserves_secrets_and_file_mode(self):
        self.instance.set_image_tag("v1.4.3")
        contents = self.instance.env_file.read_text()
        self.assertIn("MARIADB_PASSWORD=keep-me", contents)
        self.assertIn("FEATHERPANEL_IMAGE_TAG=v1.4.3", contents)
        self.assertNotIn("FEATHERPANEL_IMAGE_TAG=v1.4.2", contents)
        self.assertEqual(self.instance.env_file.stat().st_mode & 0o777, 0o600)


if __name__ == "__main__":
    unittest.main()
