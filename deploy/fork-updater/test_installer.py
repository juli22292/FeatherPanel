import importlib.util
import io
import json
import re
import sys
import tarfile
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import installer  # noqa: E402


def binding(address="", port="4831", other=None):
    return {"HostConfig": {"PortBindings": {"80/tcp": [{"HostIp": address, "HostPort": port}], **(other or {})}}}


class InstallerTests(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        patcher = patch.object(installer, "ROOT", self.root)
        patcher.start()
        self.addCleanup(patcher.stop)
        self.instance = installer.Installer("v1.6.2.4")

    def detect(self, containers="", volumes="", image=None):
        def run(command, **_):
            return containers if command[1] == "ps" else volumes
        backend = {"Config": {"Image": image}} if image else None
        with patch.object(installer, "run", side_effect=run), patch.object(installer, "inspect", return_value=backend):
            return self.instance.detect()

    def test_upstream_version_matches_the_panel(self):
        source = (HERE.parent.parent / "backend/app/Services/Updates/OfficialReset.php").read_text()
        self.assertEqual(re.search(r"UPSTREAM_VERSION = '(v[\d.]+)'", source).group(1), installer.UPSTREAM_VERSION)

    def test_detects_what_is_installed(self):
        self.assertEqual(self.detect(), "new")
        self.assertEqual(self.detect(image="ghcr.io/juli22292/featherpanel-backend:v1.6.2.3"), "fork")
        self.assertEqual(self.detect(image="ghcr.io/mythicalltd/featherpanel-backend:latest"), "official")
        # Other containers on the machine do not matter.
        self.assertEqual(self.detect(containers="web\tnginx:latest\nwings\tghcr.io/mythicalltd/featherwings:latest", volumes="other"), "new")

    def test_unknown_states_are_refused(self):
        for options in ({"image": "featherpanel-backend:local"}, {"volumes": "featherpanel_mariadb_data"},
                        {"containers": "featherpanel_mysql\tmariadb:latest"}, {"containers": "panel\tghcr.io/mythicalltd/featherpanel:latest"}):
            with self.subTest(options), self.assertRaises(installer.Stop):
                self.detect(**options)
        (self.root / ".env").write_text("MARIADB_PASSWORD=x\n")
        with self.assertRaises(installer.Stop):
            self.detect()
        (self.root / ".install_mode").write_text("source\n")
        with self.assertRaisesRegex(installer.Stop, "ohne Docker"):
            self.detect()

    def test_an_unfinished_installation_is_resumed(self):
        (self.root / ".env").write_text("FEATHERPANEL_IMAGE_TAG=v1.6.2.4\n")
        (self.root / "docker-compose.yml").write_text("image: ghcr.io/juli22292/featherpanel-backend:x\n")
        self.assertEqual(self.detect(volumes="featherpanel_mariadb_data"), "resume")

    def test_address_and_port_are_taken_from_the_container(self):
        self.assertEqual(self.instance.published(binding("127.0.0.1", "80")), ("127.0.0.1", "80"))
        for broken in (binding(port=""), binding(other={"443/tcp": []}), {"HostConfig": {"PortBindings": None}}):
            with self.assertRaises(installer.Stop):
                self.instance.published(broken)

    def test_the_environment_keeps_own_lines_and_the_token(self):
        (self.root / ".env").write_text('# mine\nMARIADB_PASSWORD="a=b"\nDOCKER_UPDATER_TOKEN="secret"\nFEATHERPANEL_PANEL_PORT=1\nOTHER=1\n')
        with patch.object(installer, "inspect", return_value=binding("::", "8080")):
            lines = self.instance.new_environment().splitlines()
        self.assertEqual(lines, ["# mine", 'MARIADB_PASSWORD="a=b"', "OTHER=1", "DOCKER_UPDATER_TOKEN=secret",
                                 "FEATHERPANEL_BIND_ADDRESS=[::]", "FEATHERPANEL_PANEL_PORT=8080", "FEATHERPANEL_IMAGE_TAG=v1.6.2.4"])

    def test_customizations_are_found(self):
        old = {"services": {"backend": {"image": "a", "environment": {"A": "1", "DOCKER_UPDATER_TOKEN": "x"}}}, "volumes": {"v": {}}}
        new = json.loads(json.dumps(old))
        new["services"]["backend"].update(image="b")
        new["services"]["backend"]["environment"].update(DOCKER_UPDATER_TOKEN="y", UPDATE_REPOSITORY="z")
        self.assertEqual(self.instance.customizations(old, new), [])
        old["services"]["backend"]["environment"]["OWN"] = "1"
        old["services"]["backend"]["labels"] = {"traefik": "1"}
        old["services"]["extra"] = {}
        self.assertEqual(self.instance.customizations(old, new), ["zusätzlicher Dienst extra", "backend: OWN", "backend: labels"])

    def test_backups_from_before_a_move_are_not_offered(self):
        updates = [{"id": "a" * 32, "action": "update", "result": "success", "from": "v1.6.2.3", "to": "v1.6.2.4", "backup": "b" * 32}]
        (self.instance.backup_root / ("b" * 32)).mkdir(parents=True)
        (self.instance.backup_root / ("b" * 32) / "manifest.json").write_text("{}")
        with patch.object(self.instance, "installed_version", return_value="v1.6.2.4"):
            self.assertIsNotNone(self.instance.restorable(updates))
            self.assertIsNone(self.instance.restorable([{"id": "c" * 32, "action": "adopt", "result": "success"}, *updates]))

    def test_volumes_can_be_extracted_without_filter_support(self):
        def archive(*members):
            data = io.BytesIO()
            with tarfile.open(fileobj=data, mode="w:gz") as output:
                for name, kind, link in members:
                    entry = tarfile.TarInfo(name)
                    entry.type, entry.linkname, entry.mode = kind, link, 0o755
                    output.addfile(entry)
            data.seek(0)
            return tarfile.open(fileobj=data, mode="r:gz")

        class OldTarfile:
            """tarfile as it is in Python 3.9.2."""
        # Newer Python versions would apply their own filter on top.
        with patch.object(installer.updater, "tarfile", OldTarfile), \
                patch.object(tarfile.TarFile, "extraction_filter", staticmethod(lambda member, _: member), create=True):
            target = self.root / "volume"
            target.mkdir()
            with archive((".", tarfile.DIRTYPE, ""), ("./data", tarfile.SYMTYPE, "/data/storage"), ("./file", tarfile.REGTYPE, "")) as good:
                self.instance.extract_volume(good, target)
            self.assertTrue((target / "data").is_symlink() and (target / "file").is_file())
            for bad in ([("../x", tarfile.REGTYPE, "")], [("/x", tarfile.REGTYPE, "")], [("null", tarfile.CHRTYPE, "")],
                        [("l", tarfile.SYMTYPE, "/etc"), ("l/x", tarfile.REGTYPE, "")], [("h", tarfile.LNKTYPE, "../../etc/passwd")]):
                with self.subTest(bad), archive(*bad) as unsafe, self.assertRaisesRegex(RuntimeError, "unsafe"):
                    self.instance.extract_volume(unsafe, target)


if __name__ == "__main__":
    unittest.main()
