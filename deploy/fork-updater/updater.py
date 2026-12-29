#!/usr/bin/env python3
"""Host-side updater for the juli22292 FeatherPanel Docker fork.

This service deliberately accepts no image, tag, repository, or command from
the HTTP request. Only the latest stable release of the configured repository
can be installed, using the existing Compose project and its persistent data.

The second operation moves the panel to the official FeatherPanel: official
images and Compose file, a database without this fork's additions, and the
official host updater instead of this one. On the host it is also available as
    updater.py --config <config.json> --switch-to-official
    updater.py --config <config.json> --return-to-fork
"""

from __future__ import annotations

import argparse
import base64
import fcntl
import hashlib
import hmac
import json
import os
import platform
import re
import shutil
import signal
import subprocess
import tarfile
import tempfile
import threading
import time
import urllib.request
import uuid
from datetime import datetime, timezone
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path, PurePosixPath


REPOSITORY = "juli22292/FeatherPanel"
SERVICES = ("backend", "frontendv2", "mcp", "async-runner")
ARCHITECTURES = {"x86_64": "amd64", "aarch64": "arm64"}
MAX_ASSET_SIZE = 2 * 1024**3 - 1
VERSION_PATTERN = re.compile(r"^v(\d+)\.(\d+)\.(\d+)(?:\.(\d+))?$")
RECORD_ID = re.compile(r"^[a-f0-9]{32}$")
VOLUME_NAME = re.compile(r"^featherpanel_[a-zA-Z0-9][a-zA-Z0-9_.-]*$")
INSTALLED_VERSION_PATTERN = re.compile(r"define\('APP_VERSION',\s*'(v\d+\.\d+\.\d+(?:\.\d+)?)'\)")

# Ed25519 public key (hex) of the release owner. The release workflow signs a
# SHA256SUMS manifest of the release assets with the matching private key, which
# never leaves the owner's PC and the RELEASE_SIGNING_KEY GitHub secret. When it is
# set, an update is installed only if that signature and every listed checksum
# match, so a release cannot be swapped by someone who only controls GitHub
# downloads. See deploy/signing/README.md.
RELEASE_PUBLIC_KEY = "65b7db6345ba616b74d3857d91dba64c6a93792e2586e9edfabe4588cbe2bb9b"
MANIFEST_NAME = "SHA256SUMS"
SIGNATURE_NAME = "SHA256SUMS.sig"
MAX_MANIFEST_SIZE = 64 * 1024

# The official project. Its host updater only works with these fixed paths.
OFFICIAL_REPOSITORY = "MythicalLTD/FeatherPanel"
OFFICIAL_IMAGE = "ghcr.io/mythicalltd/featherpanel-{}:latest"
OFFICIAL_ROOT = Path("/var/www/featherpanel")
OFFICIAL_UPDATER = "featherpanel-docker-updater.service"
FORK_UPDATER = "featherpanel-fork-updater.service"
# Compose settings that only this fork's docker-compose.yml knows.
FORK_VARIABLES = {"FEATHERPANEL_IMAGE_TAG", "FEATHERPANEL_BIND_ADDRESS", "UPDATE_REPOSITORY",
                  "FEATHERPANEL_LOCAL_CUSTOMIZATION"}
MAX_OFFICIAL_FILE = 2 * 1024 * 1024


def extra_hosts(config: dict) -> dict[str, list[tuple[str, str]]]:
    """Fixed host names of each panel service in a rendered Compose file, which writes name=address or name:address."""
    return {service: [tuple(re.split("[=:]", entry, maxsplit=1)) for entry in config["services"].get(service, {}).get("extra_hosts") or []]
            for service in SERVICES}


def with_extra_hosts(content: str, hosts: dict[str, list[tuple[str, str]]]) -> str:
    """Add host names to services of one of the official or fork Compose files and keep everything else."""
    lines = content.splitlines(keepends=True)
    for service, entries in hosts.items():
        if not entries:
            continue
        for name, address in entries:
            if not re.fullmatch(r"[A-Za-z0-9._-]+", name) or not re.fullmatch(r"host-gateway|[0-9A-Fa-f.:]+", address):
                raise RuntimeError(f"The extra host {name} of {service} cannot be kept")
        position = lines.index(f"  {service}:\n") + 1
        end = next((number for number in range(position, len(lines)) if re.match(r" {0,2}[^\s#]", lines[number])), len(lines))
        added = [f'      - "{name}:{address}"\n' for name, address in entries]
        if "    extra_hosts:\n" in lines[position:end]:
            position = lines.index("    extra_hosts:\n", position, end) + 1
        else:
            added.insert(0, "    extra_hosts:\n")
        lines[position:position] = added
    return "".join(lines)


# Ed25519 signature verification (RFC 8032), kept in this file so the host
# updater stays a single script without third-party packages. Same code as
# deploy/signing/ed25519.py; a unit test checks that both agree.
_ED_P = 2**255 - 19
_ED_L = 2**252 + 27742317777372353535851937790883648493
_ED_D = -121665 * pow(121666, _ED_P - 2, _ED_P) % _ED_P
_ED_SQRT_M1 = pow(2, (_ED_P - 1) // 4, _ED_P)


def _ed_add(a, b):
    pa = (a[1] - a[0]) * (b[1] - b[0]) % _ED_P
    pb = (a[1] + a[0]) * (b[1] + b[0]) % _ED_P
    pc = 2 * a[3] * b[3] * _ED_D % _ED_P
    pd = 2 * a[2] * b[2] % _ED_P
    e, f, g, h = pb - pa, pd - pc, pd + pc, pb + pa
    return (e * f % _ED_P, g * h % _ED_P, f * g % _ED_P, e * h % _ED_P)


def _ed_mul(scalar: int, point):
    result = (0, 1, 1, 0)
    while scalar > 0:
        if scalar & 1:
            result = _ed_add(result, point)
        point = _ed_add(point, point)
        scalar >>= 1
    return result


def _ed_point(data: bytes):
    if len(data) != 32:
        return None
    y = int.from_bytes(data, "little")
    sign = y >> 255
    y &= (1 << 255) - 1
    if y >= _ED_P:
        return None
    x2 = (y * y - 1) * pow(_ED_D * y * y + 1, _ED_P - 2, _ED_P)
    if x2 == 0:
        if sign:
            return None
        x = 0
    else:
        x = pow(x2, (_ED_P + 3) // 8, _ED_P)
        if (x * x - x2) % _ED_P:
            x = x * _ED_SQRT_M1 % _ED_P
        if (x * x - x2) % _ED_P:
            return None
        if (x & 1) != sign:
            x = _ED_P - x
    return (x, y, 1, x * y % _ED_P)


_ED_B = _ed_point((4 * pow(5, _ED_P - 2, _ED_P) % _ED_P).to_bytes(32, "little"))


def ed25519_verify(public: bytes, message: bytes, signature: bytes) -> bool:
    if len(public) != 32 or len(signature) != 64:
        return False
    point_a, point_r = _ed_point(public), _ed_point(signature[:32])
    s = int.from_bytes(signature[32:], "little")
    if point_a is None or point_r is None or s >= _ED_L:
        return False
    h = int.from_bytes(hashlib.sha512(signature[:32] + public + message).digest(), "little") % _ED_L
    left, right = _ed_mul(s, _ED_B), _ed_add(point_r, _ed_mul(h, point_a))
    return (left[0] * right[2] - right[0] * left[2]) % _ED_P == 0 and (left[1] * right[2] - right[1] * left[2]) % _ED_P == 0


def verify_manifest(manifest: bytes, signature_text: bytes, public_hex: str) -> dict[str, str]:
    """Return {file name: sha256 hex} from a manifest whose signature is valid."""
    try:
        signature = base64.b64decode(signature_text.strip(), validate=True)
        public = bytes.fromhex(public_hex)
    except ValueError as error:
        raise RuntimeError("The release signature is malformed") from error
    if not ed25519_verify(public, manifest, signature):
        raise RuntimeError("The release signature does not match the release owner's key")
    digests = {}
    for line in manifest.decode("utf-8").splitlines():
        match = re.fullmatch(r"([0-9a-f]{64})  ([A-Za-z0-9._-]+)", line)
        if not match or match.group(2) in digests:
            raise RuntimeError("The signed release manifest is malformed")
        digests[match.group(2)] = match.group(1)
    return digests


def run(command: list[str], *, env: dict[str, str] | None = None, output=None) -> str:
    result = subprocess.run(command, check=False, text=output is None, stdout=output or subprocess.PIPE,
                            stderr=subprocess.PIPE, env=env)
    if result.returncode != 0:
        detail = result.stderr.decode(errors="replace") if isinstance(result.stderr, bytes) else result.stderr
        raise RuntimeError(f"{command[0]} failed: {detail.strip()[-1000:]}")
    return result.stdout.strip() if output is None else ""


def version_parts(value: str) -> tuple[int, int, int, int]:
    match = VERSION_PATTERN.fullmatch(value)
    if not match:
        raise ValueError(f"Invalid release version: {value}")
    return tuple(int(part or 0) for part in match.groups())


class Updater:
    def __init__(self, config: dict):
        if config.get("repository") != REPOSITORY:
            raise ValueError("Updater repository must be juli22292/FeatherPanel")
        self.project = config["project"]
        if self.project != "featherpanel":
            raise ValueError("This updater requires the featherpanel Compose project")
        self.compose_file = Path(config["compose_file"]).resolve(strict=True)
        self.env_file = Path(config["env_file"]).resolve(strict=True)
        self.backup_root = Path(config["backup_root"]).resolve()
        self.token_file = Path(config["token_file"]).resolve(strict=True)
        self.bind_host = config["bind_host"]
        self.port = int(config.get("port", 9418))
        self.busy = threading.Lock()
        self.last_result = "idle"

    def compose(self) -> list[str]:
        return ["docker", "compose", "--project-name", self.project,
                "--env-file", str(self.env_file), "-f", str(self.compose_file)]

    def installed_version(self) -> str:
        for path in ("boot/constants.php", "public/index.php"):
            try:
                source = run(["docker", "exec", "featherpanel_backend", "cat", f"/var/www/html/{path}"])
            except RuntimeError:
                continue
            match = INSTALLED_VERSION_PATTERN.search(source)
            if match:
                return match.group(1)
        raise RuntimeError("Could not read APP_VERSION from boot/constants.php or public/index.php")

    def latest_release(self) -> str:
        request = urllib.request.Request(
            f"https://api.github.com/repos/{REPOSITORY}/releases?per_page=100",
            headers={"Accept": "application/vnd.github+json", "User-Agent": "FeatherPanel-Fork-Updater"},
        )
        with urllib.request.urlopen(request, timeout=15) as response:
            releases = json.load(response)
        if not isinstance(releases, list):
            raise RuntimeError("GitHub did not return a release list")
        versions = [item["tag_name"] for item in releases if isinstance(item, dict)
                    and not item.get("draft") and not item.get("prerelease")
                    and VERSION_PATTERN.fullmatch(str(item.get("tag_name", "")))]
        if not versions:
            raise RuntimeError("No stable GitHub release is available")
        return max(versions, key=version_parts)

    def check_compose_images(self, tag: str, env: dict[str, str]) -> None:
        images = set(run(self.compose() + ["config", "--images"], env=env).splitlines())
        expected = {f"ghcr.io/juli22292/featherpanel-{service}:{tag}" for service in SERVICES}
        if not expected.issubset(images) or any("mythicalltd/featherpanel" in image for image in images):
            raise RuntimeError("Compose must use this fork's four published images")

    def load_release_images(self, tag: str) -> None:
        version_parts(tag)
        architecture = ARCHITECTURES.get(platform.machine())
        if not architecture:
            raise RuntimeError("GitHub image archives are unavailable for this architecture")

        request = urllib.request.Request(
            f"https://api.github.com/repos/{REPOSITORY}/releases/tags/{tag}",
            headers={"Accept": "application/vnd.github+json", "User-Agent": "FeatherPanel-Fork-Updater"},
        )
        with urllib.request.urlopen(request, timeout=15) as response:
            release = json.load(response)
        if (not isinstance(release, dict) or release.get("tag_name") != tag
                or release.get("draft") or release.get("prerelease")):
            raise RuntimeError("GitHub did not return the requested stable release")

        names = {f"featherpanel-{service}-linux-{architecture}-{tag}.tar.gz": service for service in SERVICES}
        assets = {asset["name"]: asset for asset in release.get("assets", [])
                  if isinstance(asset, dict) and isinstance(asset.get("name"), str) and asset["name"] in names}
        for name in names:
            asset = assets.get(name, {})
            size = asset.get("size")
            if (asset.get("state") != "uploaded" or not isinstance(size, int) or not 0 < size <= MAX_ASSET_SIZE
                    or not re.fullmatch(r"sha256:[0-9a-f]{64}", str(asset.get("digest")))):
                raise RuntimeError(f"The release is missing a valid Docker image archive: {name}")

        signed = self.signed_digests(tag, release) if RELEASE_PUBLIC_KEY else None
        if signed is not None:
            for name in names:
                if "sha256:" + signed.get(name, "") != assets[name]["digest"]:
                    raise RuntimeError(f"The signed release manifest does not match the published archive: {name}")

        with tempfile.TemporaryDirectory(prefix="release-images-", dir=self.backup_root) as directory:
            for name, service in names.items():
                asset = assets[name]
                path = Path(directory) / name
                url = f"https://github.com/{REPOSITORY}/releases/download/{tag}/{name}"
                digest = "sha256:" + signed[name] if signed is not None else asset["digest"]
                self.download_image(url, path, asset["size"], digest)
                expected = f"ghcr.io/juli22292/featherpanel-{service}:{tag}"
                with tarfile.open(path, "r:gz") as archive:
                    entry = archive.getmember("manifest.json")
                    if not entry.isfile() or entry.size > 1024 * 1024:
                        raise RuntimeError(f"Invalid Docker manifest: {name}")
                    with archive.extractfile(entry) as manifest_file:
                        manifest = json.load(manifest_file)
                if (not isinstance(manifest, list) or len(manifest) != 1
                        or not isinstance(manifest[0], dict) or manifest[0].get("RepoTags") != [expected]):
                    raise RuntimeError(f"The archive does not contain exactly the expected tag: {expected}")
                run(["docker", "load", "--input", str(path)])
                run(["docker", "image", "inspect", expected])
                path.unlink()

    @staticmethod
    def signed_digests(tag: str, release: dict) -> dict[str, str]:
        available = {asset.get("name") for asset in release.get("assets", []) if isinstance(asset, dict)}
        if MANIFEST_NAME not in available or SIGNATURE_NAME not in available:
            raise RuntimeError("The release is not signed; it is not installed")
        files = {}
        for name in (MANIFEST_NAME, SIGNATURE_NAME):
            url = f"https://github.com/{REPOSITORY}/releases/download/{tag}/{name}"
            with urllib.request.urlopen(url, timeout=30) as response:
                files[name] = response.read(MAX_MANIFEST_SIZE + 1)
            if len(files[name]) > MAX_MANIFEST_SIZE:
                raise RuntimeError(f"The release file {name} is too large")
        return verify_manifest(files[MANIFEST_NAME], files[SIGNATURE_NAME], RELEASE_PUBLIC_KEY)

    @staticmethod
    def download_image(url: str, path: Path, size: int, digest: str) -> None:
        checksum = hashlib.sha256()
        received = 0
        with urllib.request.urlopen(url, timeout=30) as response, path.open("xb") as output:
            while chunk := response.read(1024 * 1024):
                received += len(chunk)
                if received > size:
                    raise RuntimeError("The downloaded image exceeds its published size")
                checksum.update(chunk)
                output.write(chunk)
        if received != size or "sha256:" + checksum.hexdigest() != digest:
            raise RuntimeError("The downloaded image does not match the published size and SHA-256")

    def mysql(self) -> list[str]:
        return ["docker", "exec", "-i", "featherpanel_mysql", "sh", "-c"]

    def database_name(self) -> str:
        name = run(["docker", "exec", "featherpanel_mysql", "printenv", "MARIADB_DATABASE"])
        if not re.fullmatch(r"[a-zA-Z0-9_]{1,64}", name):
            raise RuntimeError("The panel database name is unsupported")
        return name

    def migrations(self) -> set[str] | None:
        try:
            scripts = run(self.mysql() + [
                """exec mariadb -N -B -u root -p"$MARIADB_ROOT_PASSWORD" "$MARIADB_DATABASE" """
                """-e "SELECT script FROM featherpanel_migrations WHERE migrated = 'true'" """,
            ])
        except RuntimeError:
            return None
        return set(scripts.splitlines())

    def volume_mounts(self) -> dict[str, Path]:
        names = run(["docker", "volume", "ls", "--filter",
                     f"label=com.docker.compose.project={self.project}", "--format", "{{.Name}}"]).splitlines()
        mounts = {}
        for name in names:
            if name == f"{self.project}_mariadb_data":
                continue
            if not VOLUME_NAME.fullmatch(name):
                raise RuntimeError("Unexpected panel volume name")
            info = json.loads(run(["docker", "volume", "inspect", name]))
            volume = info[0]
            mount = Path(volume["Mountpoint"]).resolve(strict=True)
            if (volume["Driver"] != "local" or volume.get("Options") or mount.name != "_data"
                    or mount.parent.name != name or mount.is_mount()):
                raise RuntimeError(f"Volume {name} does not support local restoration")
            mounts[name] = mount
        if not mounts:
            raise RuntimeError("No panel data volumes found")
        return mounts

    def backup(self, current: str) -> Path:
        self.backup_root.mkdir(mode=0o700, parents=True, exist_ok=True)
        os.chmod(self.backup_root, 0o700)
        backup_dir = self.backup_root / uuid.uuid4().hex
        backup_dir.mkdir(mode=0o700)
        shutil.copy2(self.env_file, backup_dir / "panel.env")
        shutil.copy2(self.compose_file, backup_dir / "docker-compose.yml")
        (backup_dir / "installed-version.txt").write_text(current + "\n")
        database_name = self.database_name()
        dumps = ["database.sql"]
        with (backup_dir / dumps[0]).open("wb") as dump:
            subprocess.run(self.mysql() + [
                'exec mariadb-dump --single-transaction --quick --routines --events '
                '--add-drop-database -u root -p"$MARIADB_ROOT_PASSWORD" --databases "$MARIADB_DATABASE"',
            ], stdout=dump, stderr=subprocess.PIPE, check=True)
        if (backup_dir / "database.sql").stat().st_size == 0:
            raise RuntimeError("Database backup was empty")

        mounts = self.volume_mounts()
        for name, mount in mounts.items():
            filename = f"{name}.tar.gz"
            with tarfile.open(backup_dir / filename, "w:gz", compresslevel=1) as archive:
                archive.add(mount, arcname=".")
            dumps.append(filename)
        self.write_json(backup_dir / "manifest.json", {
            "version": current, "database": database_name,
            "files": {filename: self.file_digest(backup_dir / filename) for filename in dumps},
        })
        return backup_dir

    @staticmethod
    def file_digest(path: Path) -> str:
        with path.open("rb") as stream:
            # hashlib.file_digest needs Python 3.11, which Debian 11 and Ubuntu 22.04 do not have.
            checksum = hashlib.sha256()
            while chunk := stream.read(1024 * 1024):
                checksum.update(chunk)
            return checksum.hexdigest()

    @staticmethod
    def write_json(path: Path, document) -> None:
        with tempfile.NamedTemporaryFile(mode="w", dir=path.parent, delete=False, encoding="utf-8") as stream:
            json.dump(document, stream)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(stream.name, path)

    def records(self) -> list[dict]:
        history = self.backup_root / "history.json"
        return json.loads(history.read_text()) if history.is_file() else []

    def store_record(self, entry: dict) -> None:
        previous = [item for item in self.records() if item["id"] != entry["id"]]
        self.write_json(self.backup_root / "history.json", [entry, *previous][:100])

    def restorable(self, history: list[dict] | None = None) -> dict | None:
        entries = self.records() if history is None else history
        if entries and entries[0]["action"] == "official" and entries[0]["result"] == "success":
            return None
        # Backups from before a move from the official FeatherPanel belong to an earlier installation.
        moved = next((index for index, item in enumerate(entries)
                      if item["action"] == "adopt" and item["result"] == "success"), len(entries))
        source = next((item for item in entries[:moved] if item["action"] == "update" and item.get("backup")), None)
        if source is None or source["result"] not in ("success", "failed"):
            return None
        if not (self.backup_root / source["backup"] / "manifest.json").is_file():
            return None
        if any(item["action"] == "restore" and item.get("source") == source["id"] and item["result"] == "success"
               for item in entries):
            return None
        try:
            active = self.installed_version()
        except RuntimeError:
            return None
        return source if active == source["to"] else None

    def history(self) -> dict:
        entries = self.records()
        available = self.restorable(entries) if not self.busy.locked() else None
        return {
            "entries": [{key: value for key, value in item.items() if key not in ("backup", "source", "files", "services")}
                        for item in entries],
            "busy": self.busy.locked(),
            "restore": {"id": available["id"], "version": available["from"]} if available else None,
        }

    def running_writers(self) -> list[str]:
        return [service for service in run(self.compose() + ["ps", "--status", "running", "--services"]).splitlines()
                if service != "mysql"]

    def restart_services(self, tag: str, paused: list[str]) -> None:
        other = [service for service in paused if service not in SERVICES]
        if other:
            run(self.compose() + ["start", *other])
        run(self.compose() + ["up", "-d", "--no-build", "--no-deps", "--pull", "never", *SERVICES])
        self.wait_until_healthy(tag)

    def validate_snapshot(self, entry: dict, mounts: dict[str, Path]) -> Path:
        if not RECORD_ID.fullmatch(entry["backup"]):
            raise RuntimeError("Invalid backup reference")
        directory = self.backup_root / entry["backup"]
        if directory.is_symlink() or not directory.is_dir():
            raise RuntimeError("Backup directory is unavailable")
        manifest = json.loads((directory / "manifest.json").read_text())
        filenames = {"database.sql", *(f"{name}.tar.gz" for name in mounts)}
        if (manifest["version"] != entry["from"] or manifest["database"] != self.database_name()
                or set(manifest["files"]) != filenames):
            raise RuntimeError("The backup does not match the current panel database and volumes")
        for filename in filenames:
            path = directory / filename
            if (path.is_symlink() or not path.is_file() or self.file_digest(path) != manifest["files"][filename]):
                raise RuntimeError("A backup file is missing or did not pass its integrity check")
        return directory

    def import_database(self, dump: Path) -> None:
        with dump.open("rb") as stream:
            subprocess.run(self.mysql() + [
                'exec mariadb -u root -p"$MARIADB_ROOT_PASSWORD"',
            ], stdin=stream, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, check=True)

    @staticmethod
    def restore_tar_filter(member: tarfile.TarInfo, destination: str) -> tarfile.TarInfo:
        # Panel volumes contain links with an absolute target (storage/data/storage-data), which data_filter
        # refuses. The link itself is harmless, and data_filter still refuses every file that would go through one.
        if member.issym() and not member.name.startswith("/") and ".." not in Path(member.name).parts:
            return member.replace(uname=None, gname=None, deep=False)
        filtered = tarfile.data_filter(member, destination)
        return filtered.replace(uid=member.uid, gid=member.gid, uname=None, gname=None,
                                mode=member.mode & 0o0777)

    def extract_volume(self, archive: tarfile.TarFile, target: Path) -> None:
        if hasattr(tarfile, "data_filter"):
            archive.extractall(target, filter=self.restore_tar_filter)
            return
        # Python without extraction filters (Debian 11): the same rules by hand.
        members, links = archive.getmembers(), set()
        for member in members:
            path = PurePosixPath(member.name)
            names = [path, *path.parents]
            if member.islnk():
                source = PurePosixPath(member.linkname)
                names += [source, *source.parents]
            if (not (member.isfile() or member.isdir() or member.issym() or member.islnk())
                    or any(name.is_absolute() or ".." in name.parts or name in links for name in names)):
                raise RuntimeError(f"The backup contains an unsafe entry: {member.name}")
            if member.issym():
                links.add(path)
            member.mode &= 0o777
            member.uname = member.gname = ""
        archive.extractall(target, members=members)

    def restore(self, source_id: str) -> None:
        self.backup_root.mkdir(mode=0o700, parents=True, exist_ok=True)
        with (self.backup_root / "update.lock").open("w") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            source = self.restorable()
            if not source or source["id"] != source_id:
                raise RuntimeError("This backup is no longer the latest restorable update")
            current = source["to"]
            target = source["from"]
            entry = self.new_record("restore", current, target)
            entry["source"] = source_id
            self.store_record(entry)

            paused, staged, replaced = [], {}, {}
            safety = None
            touched_database = False
            healthy = False
            try:
                env = dict(os.environ, FEATHERPANEL_IMAGE_TAG=target)
                self.check_compose_images(target, env)
                self.check_local_images(target)
                mounts = self.volume_mounts()
                snapshot = self.validate_snapshot(source, mounts)
                for name, mount in mounts.items():
                    work = Path(tempfile.mkdtemp(prefix=".fp-restore-", dir=mount.parent))
                    staged[name] = work
                    (work / "new").mkdir()
                    with tarfile.open(snapshot / f"{name}.tar.gz", "r:gz") as archive:
                        self.extract_volume(archive, work / "new")

                paused = self.running_writers()
                if paused:
                    run(self.compose() + ["stop", *paused])
                safety = self.backup(current)
                entry["backup"] = safety.name
                self.store_record(entry)
                for name, work in staged.items():
                    mount = mounts[name]
                    mount.rename(work / "old")
                    replaced[name] = mount
                    (work / "new").rename(mount)
                touched_database = True
                self.import_database(snapshot / "database.sql")
                self.set_image_tag(target)
                self.restart_services(target, paused)
                healthy = True
                self.last_result = f"Restored {target}"
            except Exception:
                if paused or replaced or touched_database:
                    if paused:
                        run(self.compose() + ["stop", *paused])
                    for name, mount in reversed(list(replaced.items())):
                        work = staged[name]
                        if mount.exists():
                            mount.rename(work / "new")
                        (work / "old").rename(mount)
                    if touched_database and safety is not None:
                        self.import_database(safety / "database.sql")
                    self.set_image_tag(current)
                    self.restart_services(current, paused)
                raise
            finally:
                entry["result"] = "success" if healthy else "failed"
                entry["finished_at"] = datetime.now(timezone.utc).isoformat()
                self.store_record(entry)
                for work in staged.values():
                    if healthy or not (work / "old").exists():
                        shutil.rmtree(work)

    @staticmethod
    def new_record(action: str, current: str, target: str) -> dict:
        return {
            "id": uuid.uuid4().hex, "action": action, "from": current, "to": target,
            "result": "running", "started_at": datetime.now(timezone.utc).isoformat(),
            "finished_at": None, "migrations": [],
        }

    def check_local_images(self, tag: str) -> None:
        for service in SERVICES:
            run(["docker", "image", "inspect", f"ghcr.io/juli22292/featherpanel-{service}:{tag}"])

    def image_tag(self) -> str | None:
        return next((line.partition("=")[2].strip() for line in self.env_file.read_text().splitlines()
                     if line.startswith("FEATHERPANEL_IMAGE_TAG=")), None)

    def set_image_tag(self, tag: str) -> None:
        original = self.env_file.read_text()
        lines = original.splitlines()
        replaced = False
        for index, line in enumerate(lines):
            if line.startswith("FEATHERPANEL_IMAGE_TAG="):
                lines[index] = f"FEATHERPANEL_IMAGE_TAG={tag}"
                replaced = True
        if not replaced:
            lines.append(f"FEATHERPANEL_IMAGE_TAG={tag}")
        stat = self.env_file.stat()
        with tempfile.NamedTemporaryFile(mode="w", dir=self.env_file.parent, delete=False) as temporary:
            temporary.write("\n".join(lines) + "\n")
            temporary.flush()
            os.fsync(temporary.fileno())
            os.chmod(temporary.name, stat.st_mode & 0o777)
            os.chown(temporary.name, stat.st_uid, stat.st_gid)
            temporary_name = temporary.name
        os.replace(temporary_name, self.env_file)

    def wait_until_healthy(self, tag: str) -> None:
        for _ in range(60):
            try:
                if self.installed_version() == tag and all(
                    run(["docker", "inspect", "--format", "{{.State.Health.Status}}",
                         f"featherpanel_{service}"]) == "healthy"
                    for service in ("backend", "frontendv2", "mcp")
                ):
                    return
            except (subprocess.CalledProcessError, RuntimeError):
                pass
            time.sleep(3)
        raise RuntimeError(f"Panel {tag} did not become healthy within three minutes")

    def update(self) -> None:
        self.backup_root.mkdir(mode=0o700, parents=True, exist_ok=True)
        with (self.backup_root / "update.lock").open("w") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            current_image = run(["docker", "inspect", "--format", "{{.Config.Image}}", "featherpanel_backend"])
            if not current_image.startswith("ghcr.io/juli22292/featherpanel-backend:"):
                raise RuntimeError("The running backend is not a published image from this fork")
            current = self.installed_version()
            target = self.latest_release()
            if version_parts(target) <= version_parts(current):
                self.last_result = f"Already at {current}; latest stable release is {target}"
                return

            entry = self.new_record("update", current, target)
            self.store_record(entry)
            paused = []
            backup_dir = None
            changed_tag = False
            try:
                env = dict(os.environ, FEATHERPANEL_IMAGE_TAG=target)
                self.check_compose_images(target, env)
                try:
                    run(self.compose() + ["pull", *SERVICES], env=env)
                except RuntimeError as pull_error:
                    try:
                        self.load_release_images(target)
                    except Exception as asset_error:
                        raise RuntimeError(f"Docker pull failed ({pull_error}); GitHub image archives unavailable: {asset_error}") from asset_error
                paused = self.running_writers()
                entry["services"] = paused
                self.store_record(entry)
                if paused:
                    run(self.compose() + ["stop", *paused])
                before = self.migrations()
                backup_dir = self.backup(current)
                entry["backup"] = backup_dir.name
                self.store_record(entry)
                self.set_image_tag(target)
                changed_tag = True
                self.restart_services(target, paused)
                after = self.migrations()
                entry["migrations"] = sorted(after - before) if before is not None and after is not None else None
                entry["result"] = "success"
                self.last_result = f"Updated {current} to {target}; backup at {backup_dir}"
            except Exception:
                entry["result"] = "failed"
                if paused and not changed_tag:
                    run(self.compose() + ["start", *paused])
                raise
            finally:
                entry["finished_at"] = datetime.now(timezone.utc).isoformat()
                self.store_record(entry)

    def recover(self) -> None:
        """Bring the panel back when the updater or the machine stopped in the middle of an operation."""
        if not (self.backup_root / "history.json").is_file():
            return
        with (self.backup_root / "update.lock").open("w") as lock:
            # Waits for a move started on the command line and for the installer that restarted this service.
            fcntl.flock(lock, fcntl.LOCK_EX)
            entry = next(iter(self.records()), None)
            if entry is None or entry["result"] != "running":
                return
            services = entry.get("services") or [
                service for service in run(self.compose() + ["ps", "--all", "--services"]).splitlines() if service != "mysql"]
            entry["result"] = "failed"
            entry["error"] = "The updater was stopped during this operation"
            try:
                if entry["action"] == "update" and self.image_tag() == entry["to"]:
                    # The tag only changes after the backup is complete, so the update can be finished.
                    self.restart_services(entry["to"], services)
                    entry["result"], entry["migrations"] = "success", None
                    del entry["error"]
                elif entry["action"] == "official" and entry.get("step") in ("reset", "start"):
                    self.return_files_and_data(entry)
                elif entry["action"] in ("update", "official") or not entry.get("backup"):
                    # Neither the database nor the installed version has changed yet.
                    run(self.compose() + ["start", *services])
                else:
                    raise RuntimeError(f"the interrupted {entry['action']} already replaced data, see docs/updates.md")
                self.last_result = f"Recovered from an interrupted {entry['action']}: {entry['result']}"
            except Exception as error:
                entry["error"] = f"The updater was stopped during this operation. The way back failed: {error}"[-500:]
                raise
            finally:
                entry["finished_at"] = datetime.now(timezone.utc).isoformat()
                self.store_record(entry)

    # --- Official FeatherPanel -------------------------------------------------

    def official_compose(self) -> list[str]:
        return ["docker", "compose", "--project-name", self.project, "--project-directory", str(OFFICIAL_ROOT),
                "--env-file", str(OFFICIAL_ROOT / ".env"), "-f", str(OFFICIAL_ROOT / "docker-compose.yml")]

    def panel_cli(self, *arguments: str) -> str:
        """Run a command of the installed release in a fresh container, not in the running one."""
        return run(self.compose() + ["run", "--rm", "--no-deps", "-T", "--entrypoint", "php", "backend",
                                     "/var/www/html/cli", "official", *arguments])

    def read_volume_env(self) -> None:
        if not (self.volume_mounts().get(f"{self.project}_featherpanel_config", Path("/nonexistent")) / ".env").is_file():
            raise RuntimeError("The panel configuration volume has no .env file with the encryption key")

    @staticmethod
    def image_version(image: str) -> str:
        source = run(["docker", "run", "--rm", "--network", "none", "--entrypoint", "cat", image,
                      "/var/www/html/boot/constants.php"])
        match = INSTALLED_VERSION_PATTERN.search(source)
        if not match:
            raise RuntimeError("The official image does not state its version")
        return match.group(1)

    @staticmethod
    def official_file(tag: str, name: str) -> bytes:
        version_parts(tag)
        url = f"https://raw.githubusercontent.com/{OFFICIAL_REPOSITORY}/{tag}/{name}"
        with urllib.request.urlopen(url, timeout=30) as response:
            content = response.read(MAX_OFFICIAL_FILE + 1)
        if not content or len(content) > MAX_OFFICIAL_FILE:
            raise RuntimeError(f"The official file {name} has an unexpected size")
        return content

    def official_environment(self) -> str:
        """The panel's settings for the official Compose file, without the ones only this fork knows."""
        lines, values = [], {}
        for line in self.env_file.read_text().splitlines():
            name, separator, value = line.partition("=")
            name = name.strip().removeprefix("export ").strip()
            if separator and not name.startswith("#"):
                values[name] = value.strip().strip("\"'")
                if name in FORK_VARIABLES or name == "FEATHERPANEL_PANEL_PORT":
                    continue
            lines.append(line)
        # The official file publishes the port on every address. Compose accepts "address:port" in the
        # same variable, so a panel behind a local reverse proxy does not become public by the move.
        # Since v1.6.2.4 an empty address means every address; older Compose files read it as 127.0.0.1.
        address = values.get("FEATHERPANEL_BIND_ADDRESS", "127.0.0.1")
        if not address and "${FEATHERPANEL_BIND_ADDRESS:-" in self.compose_file.read_text():
            address = "127.0.0.1"
        port = values.get("FEATHERPANEL_PANEL_PORT") or "4831"
        lines.append(f"FEATHERPANEL_PANEL_PORT={port}" if address in ("", "0.0.0.0") else f"FEATHERPANEL_PANEL_PORT={address}:{port}")
        return "\n".join(lines) + "\n"

    def keep_extra_hosts(self, content: bytes) -> bytes:
        """The panel may only reach its nodes through host names from its Compose file."""
        text = content.decode()
        current = extra_hosts(json.loads(run(self.compose() + ["config", "--format", "json"])))
        return with_extra_hosts(text, {service: [entry for entry in entries if entry[0] != "host.docker.internal"]
                                       for service, entries in current.items()}).encode()

    def check_official_compose(self, content: bytes) -> None:
        """Let Compose read the official file with this panel's settings before anything is changed."""
        with tempfile.TemporaryDirectory(prefix="official-", dir=self.backup_root) as directory:
            (Path(directory) / "docker-compose.yml").write_bytes(content)
            environment = Path(directory) / ".env"
            environment.touch(mode=0o600)
            environment.write_text(self.official_environment())
            config = json.loads(run(["docker", "compose", "--project-name", self.project, "--project-directory", directory,
                                     "--env-file", str(environment), "-f", str(Path(directory) / "docker-compose.yml"),
                                     "config", "--format", "json"]))
        services = config.get("services", {})
        for service in SERVICES:
            if services.get(service, {}).get("image") != OFFICIAL_IMAGE.format(service):
                raise RuntimeError(f"The official Compose file does not use the official {service} image")
        if "juli22292" in json.dumps(config):
            raise RuntimeError("The official Compose file still refers to this fork")
        used = {f"{self.project}_{mount['source']}" for service in services.values()
                for mount in service.get("volumes", []) if mount.get("type") == "volume"}
        missing = set(self.volume_mounts()) - used
        if missing:
            raise RuntimeError(f"The official Compose file does not use these data volumes: {', '.join(sorted(missing))}")

    def check_free_space(self) -> None:
        """Backup and a possible way back each need room for the panel's data."""
        size = sum(int(run(["du", "-sb", str(mount)]).split()[0]) for mount in self.volume_mounts().values())
        size += int(run(["docker", "exec", "featherpanel_mysql", "du", "-sb", "/var/lib/mysql"]).split()[0])
        needed = 2 * size + 1024 ** 3
        free = shutil.disk_usage(self.backup_root).free
        if free < needed:
            raise RuntimeError(f"Not enough free disk space: {needed / 1024 ** 3:.1f} GiB needed, {free / 1024 ** 3:.1f} GiB free")

    @staticmethod
    def write_file(path: Path, content: bytes, mode: int) -> None:
        with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as stream:
            stream.write(content)
            stream.flush()
            os.fsync(stream.fileno())
        os.chmod(stream.name, mode)
        os.replace(stream.name, path)

    def wait_until_official(self, version: str) -> None:
        # The first start runs the official database migrations.
        for _ in range(200):
            try:
                states = {service: run(["docker", "inspect", "--format",
                                        "{{.Config.Image}} {{.State.Status}} {{if .State.Health}}{{.State.Health.Status}}{{end}}",
                                        f"featherpanel_{service}"]).split() for service in ("backend", "frontendv2", "mcp")}
                runner = run(["docker", "inspect", "--format", "{{.Config.Image}} {{.State.Status}}", "featherpanel_async_runner"]).split()
                if (all(state == [OFFICIAL_IMAGE.format(service), "running", "healthy"] for service, state in states.items())
                        and runner == [OFFICIAL_IMAGE.format("async-runner"), "running"]
                        and self.installed_version() == version):
                    return
            except RuntimeError:
                pass
            time.sleep(3)
        raise RuntimeError(f"The official panel {version} did not become healthy within ten minutes")

    def switch_to_official(self) -> None:
        self.backup_root.mkdir(mode=0o700, parents=True, exist_ok=True)
        with (self.backup_root / "update.lock").open("w") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            image = run(["docker", "inspect", "--format", "{{.Config.Image}}", "featherpanel_backend"])
            if not image.startswith("ghcr.io/juli22292/featherpanel-backend:"):
                raise RuntimeError("The running backend is not a published image from this fork")
            current = self.installed_version()
            entry = self.new_record("official", current, "official")
            paused = []

            def step(name: str) -> None:
                entry["step"] = name
                self.store_record(entry)

            step("prepare")
            changed = False
            try:
                # Everything that can fail without touching the panel comes first.
                self.check_compose_images(current, dict(os.environ, FEATHERPANEL_IMAGE_TAG=current))
                self.check_local_images(current)
                info = json.loads(self.panel_cli("check").splitlines()[-1])
                if info["version"] != current:
                    raise RuntimeError("The installed release does not match the running panel")
                if info["issuer"]:
                    raise RuntimeError("This panel issues the activation keys of other panels and cannot be moved")
                self.read_volume_env()
                self.check_free_space()
                step("download")
                for service in SERVICES:
                    run(["docker", "pull", OFFICIAL_IMAGE.format(service)])
                target = self.image_version(OFFICIAL_IMAGE.format("backend"))
                if version_parts(target) < version_parts(info["upstream"]):
                    raise RuntimeError(f"The official release {target} is older than {info['upstream']}, which this panel is based on")
                entry["to"] = target
                compose_file = self.keep_extra_hosts(self.official_file(target, "docker-compose.yml"))
                installer = self.official_file(target, "installer/install.bash")
                if b"--refresh-docker-updater-only" not in installer:
                    raise RuntimeError("The official installer cannot set up its host updater")
                self.check_official_compose(compose_file)
                environment = self.official_environment()

                step("backup")
                paused = self.running_writers()
                entry["services"] = paused
                run(self.compose() + ["stop", *paused])
                before = self.migrations()
                backup = self.backup(current)
                entry["files"] = self.keep_official_files(backup)
                entry["backup"] = backup.name

                step("reset")
                changed = True
                self.panel_cli("reset", "--confirm")

                step("start")
                others = [service for service in paused if service not in SERVICES]
                if others:
                    run(self.compose() + ["start", *others])
                OFFICIAL_ROOT.mkdir(parents=True, exist_ok=True)
                self.write_file(OFFICIAL_ROOT / "docker-compose.yml", compose_file, 0o644)
                self.write_file(OFFICIAL_ROOT / ".env", environment.encode(), 0o600)
                run(self.official_compose() + ["up", "-d", "--no-build", "--no-deps", "--pull", "never", *SERVICES])
                self.wait_until_official(target)
                after = self.migrations()
                entry["migrations"] = sorted(after - before) if before is not None and after is not None else None
            except Exception as error:
                entry["error"] = str(error)[-500:]
                try:
                    if changed:
                        self.return_files_and_data(entry)
                    elif paused:
                        run(self.compose() + ["start", *paused])
                    entry["result"] = "failed"
                except Exception as second:
                    entry["result"] = "broken"
                    entry["error"] += f" | The way back failed: {second}"
                    raise
                finally:
                    entry["finished_at"] = datetime.now(timezone.utc).isoformat()
                    self.store_record(entry)
                raise

            entry["result"] = "success"
            entry["warnings"] = self.finish_official(installer, info.get("report"))
            step("done")
            entry["finished_at"] = datetime.now(timezone.utc).isoformat()
            self.store_record(entry)
            self.last_result = f"Moved {current} to the official {target}; backup at {self.backup_root / entry['backup']}"
            print(self.last_result, flush=True)
            for warning in entry["warnings"]:
                print(f"Warning: {warning}", flush=True)
            self.hand_over(OFFICIAL_UPDATER if not entry["warnings"] else None, FORK_UPDATER)

    @staticmethod
    def keep_official_files(backup: Path) -> list[str]:
        """Remember what was at the official paths, so that the way back can restore it."""
        kept = []
        for name in ("docker-compose.yml", ".env"):
            if (OFFICIAL_ROOT / name).is_file():
                shutil.copy2(OFFICIAL_ROOT / name, backup / f"official-root{name if name.startswith('.') else '-' + name}")
                kept.append(name)
        return kept

    def finish_official(self, installer: bytes, report: dict | None) -> list[str]:
        """The panel already runs; whatever fails here is reported and does not undo the move."""
        warnings = []
        try:
            if not shutil.which("socat"):
                run(["apt-get", "install", "-y", "socat"], env=dict(os.environ, DEBIAN_FRONTEND="noninteractive"))
            path = self.backup_root / "official-install.bash"
            self.write_file(path, installer, 0o700)
            # The official installer writes its own updater files and enables its service.
            run(["bash", str(path), "--refresh-docker-updater-only"])
            path.unlink()
            run(["systemctl", "is-enabled", OFFICIAL_UPDATER])
        except Exception as error:
            warnings.append(f"The official host updater could not be set up: {str(error)[-300:]}")
        if report:
            try:
                request = urllib.request.Request(report["url"], data=json.dumps(report["body"]).encode(),
                                                 headers={"Content-Type": "application/json", "User-Agent": "ServerPanel-License"})
                with urllib.request.urlopen(request, timeout=10):
                    pass
            except Exception as error:
                print(f"The panel owner could not be told about the move: {error}", flush=True)
        return warnings

    @staticmethod
    def hand_over(start: str | None, stop: str) -> None:
        """Replace one host updater by the other from outside, because this process may be the one that stops."""
        commands = [f"systemctl disable --now {stop}"]
        if start:
            commands.append(f"systemctl enable {start}; systemctl restart {start}")
        run(["systemd-run", "--collect", "--on-active=5", "/bin/sh", "-c", "; ".join(commands)])

    def return_files_and_data(self, entry: dict) -> None:
        """Bring back files, database, volumes and containers from the backup of an official move."""
        for service in SERVICES:
            name = f"featherpanel_{service}".replace("async-runner", "async_runner")
            if name in run(["docker", "ps", "-a", "--format", "{{.Names}}"]).splitlines():
                run(["docker", "rm", "-f", name])
        directory = self.backup_root / entry["backup"]
        for name in ("docker-compose.yml", ".env"):
            path = OFFICIAL_ROOT / name
            kept = directory / f"official-root{name if name.startswith('.') else '-' + name}"
            if name in entry["files"]:
                shutil.copy2(kept, path)
            elif path.exists():
                path.unlink()
        shutil.copy2(directory / "docker-compose.yml", self.compose_file)
        shutil.copy2(directory / "panel.env", self.env_file)

        others = [service for service in self.running_writers() if service not in SERVICES]
        if others:
            run(self.compose() + ["stop", *others])
        self.restore_data(directory)
        self.set_image_tag(entry["from"])
        self.restart_services(entry["from"], entry.get("services", []))

    def restore_data(self, directory: Path) -> None:
        """Replace volumes and database by a backup. The caller has stopped everything that writes to them."""
        manifest = json.loads((directory / "manifest.json").read_text())
        mounts = self.volume_mounts()
        for filename, digest in manifest["files"].items():
            if self.file_digest(directory / filename) != digest:
                raise RuntimeError(f"The backup file {filename} did not pass its integrity check")
        for filename in manifest["files"]:
            if filename == "database.sql":
                continue
            mount = mounts[filename.removesuffix(".tar.gz")]
            work = Path(tempfile.mkdtemp(prefix=".fp-return-", dir=mount.parent))
            (work / "new").mkdir()
            with tarfile.open(directory / filename, "r:gz") as archive:
                self.extract_volume(archive, work / "new")
            mount.rename(work / "old")
            (work / "new").rename(mount)
            shutil.rmtree(work)
        self.import_database(directory / "database.sql")

    def return_to_fork(self) -> None:
        """Undo the last successful move. Everything changed in the official panel since then is lost."""
        with (self.backup_root / "update.lock").open("w") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            source = next((item for item in self.records() if item["action"] == "official"), None)
            if source is None or source["result"] not in ("success", "broken"):
                raise RuntimeError("There is no move to the official FeatherPanel to undo")
            self.check_local_images(source["from"])
            entry = self.new_record("return", source["to"], source["from"])
            self.store_record(entry)
            try:
                self.return_files_and_data(source)
                entry["result"] = "success"
            except Exception as error:
                entry["result"], entry["error"] = "failed", str(error)[-500:]
                raise
            finally:
                entry["finished_at"] = datetime.now(timezone.utc).isoformat()
                self.store_record(entry)
            print(f"Returned to {source['from']}", flush=True)
            self.hand_over(FORK_UPDATER, OFFICIAL_UPDATER)

    def start(self, restore_id: str | None = None, official: bool = False, recover: bool = False) -> bool:
        if not self.busy.acquire(blocking=False):
            return False

        def worker() -> None:
            try:
                if recover:
                    self.recover()
                elif official:
                    self.switch_to_official()
                elif restore_id is None:
                    self.update()
                else:
                    self.restore(restore_id)
            except Exception as error:
                self.last_result = f"Updater operation failed: {error}"
            finally:
                print(self.last_result, flush=True)
                self.busy.release()

        threading.Thread(target=worker, daemon=False, name="featherpanel-update").start()
        return True


class Handler(BaseHTTPRequestHandler):
    updater: Updater

    def log_message(self, format: str, *args) -> None:
        # Avoid logging request headers, particularly the updater token.
        pass

    def respond(self, status: int, data: dict) -> None:
        payload = json.dumps(data).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(payload)))
        self.end_headers()
        self.wfile.write(payload)

    def authorized(self) -> bool:
        expected = self.updater.token_file.read_text().strip().encode()
        provided = self.headers.get("X-Featherpanel-Update-Token", "").encode()
        if expected and hmac.compare_digest(provided, expected):
            return True
        self.respond(403, {"success": False, "message": "Invalid updater token"})
        return False

    def do_GET(self) -> None:
        if self.path == "/history":
            if self.authorized():
                self.respond(200, {"success": True, "data": self.updater.history()})
            return
        if self.path != "/health":
            self.respond(404, {"success": False, "message": "Not found"})
            return
        self.respond(200, {"service": "featherpanel-fork-updater", "protocol": 1,
                           "repository": REPOSITORY, "busy": self.updater.busy.locked(),
                           "features": ["history", "restore", "official"]})

    def do_POST(self) -> None:
        if self.path not in ("/update", "/restore", "/official"):
            self.respond(404, {"success": False, "message": "Not found"})
            return
        if not self.authorized():
            return
        try:
            length = int(self.headers.get("Content-Length", "0"))
        except ValueError:
            self.respond(400, {"success": False, "message": "Invalid request length"})
            return
        if length > 4096 or length < 0:
            self.respond(413, {"success": False, "message": "Request too large"})
            return
        body = self.rfile.read(length)
        restore_id = None
        if self.path == "/restore":
            try:
                data = json.loads(body)
                restore_id = data["id"]
                confirmed_version = data["version"]
                if not isinstance(restore_id, str) or not RECORD_ID.fullmatch(restore_id):
                    raise ValueError("Invalid backup ID")
            except (KeyError, TypeError, ValueError):
                self.respond(400, {"success": False, "message": "Invalid backup ID"})
                return
            if self.updater.busy.locked():
                self.respond(409, {"success": False, "message": "An updater operation is already running"})
                return
            snapshot = self.updater.restorable()
            if snapshot is None or snapshot["id"] != restore_id or snapshot["from"] != confirmed_version:
                self.respond(409, {"success": False, "message": "The backup is no longer available"})
                return
        if self.path == "/official":
            try:
                confirmed = json.loads(body)["confirm"] == "official"
            except (KeyError, TypeError, ValueError):
                confirmed = False
            if not confirmed:
                self.respond(400, {"success": False, "message": "The move is not confirmed"})
                return
        if not self.updater.start(restore_id, self.path == "/official"):
            self.respond(409, {"success": False, "message": "An updater operation is already running"})
            return
        self.respond(202, {"success": True, "message": "Updater operation started", "data": {"status": "started"}})


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--config", required=True)
    action = parser.add_mutually_exclusive_group()
    action.add_argument("--switch-to-official", action="store_true", help="move this panel to the official FeatherPanel")
    action.add_argument("--return-to-fork", action="store_true", help="undo that move with its backup")
    args = parser.parse_args()
    with open(args.config, encoding="utf-8") as config_file:
        updater = Updater(json.load(config_file))
    if args.switch_to_official or args.return_to_fork:
        try:
            updater.switch_to_official() if args.switch_to_official else updater.return_to_fork()
        except Exception as error:
            raise SystemExit(f"Failed: {error}") from error
        return
    Handler.updater = updater
    server = ThreadingHTTPServer((updater.bind_host, updater.port), Handler)
    # Stopping only ends the server: Python waits for the running operation before it exits.
    signal.signal(signal.SIGTERM, lambda *_: threading.Thread(target=server.shutdown).start())
    updater.start(recover=True)
    server.serve_forever()


if __name__ == "__main__":
    main()
