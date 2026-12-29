#!/usr/bin/env python3
"""Installer of the juli22292 FeatherPanel fork. The install.sh in the repository root downloads and starts it.

It looks at the machine first and then does exactly one of these:
- nothing installed: a new installation under /var/www/featherpanel,
- the official FeatherPanel: checks, full backup, move to this fork, automatic way back on any failure,
- this fork: nothing except setting up or renewing the host updater,
- anything it does not know: it explains why and changes nothing.

The move itself runs in a systemd unit, so a lost SSH connection does not interrupt it, and after a
reboot in the middle of it the unit brings the official panel back.
"""

from __future__ import annotations

import argparse
import fcntl
import json
import os
import platform
import re
import secrets
import shutil
import signal
import socket
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
from datetime import datetime, timezone
from pathlib import Path

import updater
from updater import OFFICIAL_ROOT as ROOT, OFFICIAL_UPDATER, FORK_UPDATER, SERVICES, run, version_parts

# Same as OfficialReset::UPSTREAM_VERSION; a unit test compares them.
UPSTREAM_VERSION = "v1.6.0"
OLDEST_OFFICIAL = "v1.5.0"

STAGE = Path("/etc/featherpanel/fork-installer")
UNIT = "featherpanel-fork-installer.service"
UNIT_FILE = Path("/etc/systemd/system") / UNIT
UPDATER_DIR = Path("/etc/featherpanel/fork-updater")
FILES = ("installer.py", "updater.py", "install.sh", "docker-compose.yml")
FORK_IMAGE = "ghcr.io/juli22292/featherpanel-{}:{}"
OFFICIAL_IMAGE_PATTERN = r"ghcr\.io/mythicalltd/featherpanel-{}:(latest|v\d+\.\d+\.\d+(\.\d+)?)"
ALL_SERVICES = ("mysql", "redis", *SERVICES)
CONTAINERS = {service: "featherpanel_" + service.replace("-", "_") for service in ALL_SERVICES}
# Compose reads these by itself next to docker-compose.yml, or instead of it.
OVERRIDES = ("docker-compose.override.yml", "docker-compose.override.yaml", "compose.override.yml", "compose.override.yaml")
REPLACEMENTS = ("compose.yml", "compose.yaml")
# Rows in these tables are never removed by a move.
COUNTED = ("users", "servers", "nodes", "allocations", "locations", "spells", "databases", "vm_instances")
IMAGE_SPACE = 6 * 1024 ** 3
DEFAULT_PORT = 4831


class Stop(Exception):
    """A reason to end that the operator can understand. Nothing has been changed."""


def say(text: str = "") -> None:
    print(text, flush=True)


def ask(question: str) -> str:
    try:
        with open("/dev/tty", "r+b", buffering=0) as terminal:
            terminal.write(question.encode())
            answer = b""
            while not answer.endswith(b"\n"):
                part = terminal.read(1)
                if not part:
                    break
                answer += part
            return answer.decode(errors="replace").strip()
    except OSError as error:
        raise Stop("Der Installer braucht ein Terminal für Rückfragen. Starte ihn direkt in einer SSH-Sitzung.") from error


def confirm(question: str, assume_yes: bool, default: bool = True) -> bool:
    if assume_yes:
        return True
    while True:
        answer = ask(f"{question} [{'J/n' if default else 'j/N'}] ").lower()
        if not answer:
            return default
        if answer in ("j", "ja", "y", "yes"):
            return True
        if answer in ("n", "nein", "no"):
            return False
        say("Bitte mit j oder n antworten.")


def inspect(name: str) -> dict | None:
    try:
        return json.loads(run(["docker", "container", "inspect", name]))[0]
    except RuntimeError:
        return None


def service_active(name: str) -> bool:
    return subprocess.run(["systemctl", "is-active", "--quiet", name], check=False).returncode == 0


def service_enabled(name: str) -> bool:
    return subprocess.run(["systemctl", "is-enabled", "--quiet", name], check=False, stderr=subprocess.DEVNULL).returncode == 0


def environment(container: dict) -> dict[str, str]:
    return dict(item.partition("=")[::2] for item in container["Config"].get("Env") or [])


def env_values(content: str) -> dict[str, str]:
    values = {}
    for line in content.splitlines():
        name, separator, value = line.partition("=")
        if separator and not name.lstrip().startswith("#"):
            values[name.strip()] = value.strip().strip("\"'")
    return values


def with_values(content: str, values: dict[str, str]) -> str:
    """Set values in an .env file and keep every other line as it is."""
    kept = [line for line in content.splitlines() if line.partition("=")[0].strip().removeprefix("export ").strip() not in values]
    return "\n".join([*kept, *(f"{name}={value}" for name, value in values.items())]) + "\n"


def free_port(port: int, address: str = "") -> bool:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as probe:
        probe.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
        try:
            probe.bind((address, port))
        except OSError:
            return False
    return True


def bridge_gateway() -> str:
    return run(["docker", "network", "inspect", "bridge", "--format", "{{(index .IPAM.Config 0).Gateway}}"])


class Installer(updater.Updater):
    """Uses the backup and restore functions of the host updater with the official paths."""

    def __init__(self, tag: str, skip_pull: bool = False):
        version_parts(tag)
        self.tag = tag
        self.skip_pull = skip_pull
        self.project = "featherpanel"
        self.compose_file = ROOT / "docker-compose.yml"
        self.env_file = ROOT / ".env"
        self.backup_root = ROOT / "fork-update-backups"
        self.source = Path(__file__).resolve().parent
        self.last_result = ""

    # --- What is on this machine? ----------------------------------------------

    def unfinished(self) -> bool:
        entry = next(iter(self.records()), None)
        return entry is not None and entry["action"] == "adopt" and entry["result"] == "running"

    def detect(self) -> str:
        """new, resume, official or fork. Everything else is a Stop."""
        backend = inspect(CONTAINERS["backend"])
        if backend is not None:
            image = backend["Config"]["Image"]
            if image.startswith("ghcr.io/juli22292/featherpanel-backend:"):
                return "fork"
            if image.startswith("ghcr.io/mythicalltd/featherpanel-backend:"):
                return "official"
            raise Stop(f"Das installierte Panel benutzt ein unbekanntes Image ({image}).\n"
                       "Eigene oder selbst gebaute Versionen kann der Installer nicht umstellen.")
        mode = ROOT / ".install_mode"
        if (mode.is_file() and mode.read_text().strip().lower() == "source") or (ROOT / "backend").is_dir():
            raise Stop("Auf diesem Server ist FeatherPanel ohne Docker installiert (Source-Installation).\n"
                       "Diese Art der Installation kann der Installer nicht umstellen.")
        for line in run(["docker", "ps", "--all", "--format", "{{.Names}}\t{{.Image}}"]).splitlines():
            name, image = line.split("\t", 1)
            if name.startswith("featherpanel_") or re.search(r"(^|/)featherpanel(-(backend|frontendv2|mcp|async-runner|oci))?(:|@|$)", image):
                raise Stop(f"Es gibt schon einen FeatherPanel-Container ({name}), aber kein vollständiges Panel.\n"
                           "Starte das Panel zuerst wieder vollständig und führe den Installer dann noch einmal aus.")
        if (self.compose_file.is_file() and "ghcr.io/juli22292/featherpanel-backend:" in self.compose_file.read_text()
                and self.env_file.is_file() and "FEATHERPANEL_IMAGE_TAG" in env_values(self.env_file.read_text())):
            return "resume"
        volumes = [name for name in run(["docker", "volume", "ls", "--format", "{{.Name}}"]).splitlines()
                   if name.startswith("featherpanel_")]
        if volumes:
            raise Stop("Hier liegen noch Daten eines früheren FeatherPanel, das nicht läuft:\n  " + "\n  ".join(volumes)
                       + "\nDer Installer überschreibt sie nicht. Starte das alte Panel wieder oder sichere und entferne die Daten selbst.")
        if self.compose_file.exists() or self.env_file.exists():
            raise Stop(f"Unter {ROOT} liegt schon eine FeatherPanel-Konfiguration, aber es gibt keine Container dazu.\n"
                       "Der Installer überschreibt sie nicht.")
        return "new"

    # --- Official panel ---------------------------------------------------------

    @staticmethod
    def rendered(compose_files: list[Path], content_env: str) -> dict:
        with tempfile.TemporaryDirectory(prefix="featherpanel-check-") as directory:
            env_file = Path(directory) / ".env"
            env_file.touch(mode=0o600)
            env_file.write_text(content_env)
            return json.loads(run(["docker", "compose", "--project-name", "featherpanel", "--project-directory", str(ROOT),
                                   "--env-file", str(env_file), *(part for path in compose_files for part in ("-f", str(path))),
                                   "config", "--format", "json"]))

    @staticmethod
    def customizations(old: dict, new: dict) -> list[str]:
        """Changes an operator made to the official Compose file that the new file does not contain.

        Host names are left out where new_compose() carries them over."""
        found = [f"zusätzlicher Dienst {name}" for name in old["services"] if name not in new["services"]]
        found += [f"Abschnitt {key}" for key in old if key not in ("services", "name") and old[key] != new.get(key)]
        for name, service in old["services"].items():
            target = new["services"].get(name)
            if target is None:
                continue
            for key, value in service.items():
                if key in ("image", "healthcheck", "depends_on"):
                    continue
                if key == "ports" and name == "frontendv2":
                    continue
                if key == "extra_hosts" and name in SERVICES:
                    known = dict(updater.extra_hosts(new)[name])
                    found += [f"{name}: Host-Eintrag {host}" for host, address in updater.extra_hosts(old)[name]
                              if known.get(host, address) != address]
                elif key == "environment":
                    found += [f"{name}: {variable}" for variable, setting in value.items()
                              if variable != "DOCKER_UPDATER_TOKEN" and target.get(key, {}).get(variable, "") != setting]
                elif value != target.get(key):
                    found.append(f"{name}: {key}")
        return found

    def override(self) -> Path | None:
        """The operator's own Compose file next to the official one."""
        for name in REPLACEMENTS:
            if (ROOT / name).exists():
                raise Stop(f"{ROOT / name} ersetzt die offizielle docker-compose.yml. Das kann der Installer nicht übernehmen.")
        found = [ROOT / name for name in OVERRIDES if (ROOT / name).exists()]
        if len(found) > 1:
            raise Stop("Es gibt mehrere Dateien mit eigenen Docker-Anpassungen, Docker benutzt aber nur eine davon:\n  "
                       + "\n  ".join(map(str, found)))
        return found[0] if found else None

    def check_origin(self, containers: dict[str, dict], override: Path | None) -> bool:
        """The panel was started with the files that are checked here. Returns whether the override was one of them."""
        used = {}
        for service, container in containers.items():
            labels = container["Config"].get("Labels") or {}
            used[service] = labels.get("com.docker.compose.project.config_files", "")
            if labels.get("com.docker.compose.project") != "featherpanel" or labels.get("com.docker.compose.service") != service:
                raise Stop(f"Der Container {CONTAINERS[service]} gehört nicht zum Docker-Projekt featherpanel.\n"
                           "Der Installer kann nur Installationen umstellen, die mit dem offiziellen Installer gemacht wurden.")
        # Database and Redis keep their containers in a move. What matters about them is checked in check_container().
        plain, combined = str(self.compose_file), f"{self.compose_file},{override}"
        for service in SERVICES:
            if used[service] != used["backend"] or used[service] not in ((plain, combined) if override else (plain,)):
                raise Stop(f"Der Container {CONTAINERS[service]} wurde mit anderen Dateien gestartet als erwartet:\n"
                           f"  benutzt:  {used[service] or 'unbekannt'}\n  erwartet: {combined if override else plain}\n"
                           "Schicke diese Meldung deinem Anbieter.")
        return used["backend"] == combined

    def new_compose(self, old: dict, new: dict, content_env: str) -> tuple[str, list[str]]:
        """This version's Compose file with the operator's host names, and what was added."""
        known = updater.extra_hosts(new)
        hosts = {service: [entry for entry in entries if entry not in known[service]]
                 for service, entries in updater.extra_hosts(old).items()}
        content = (self.source / "docker-compose.yml").read_text()
        if not any(hosts.values()):
            return content, []
        try:
            content = updater.with_extra_hosts(content, hosts)
        except RuntimeError as error:
            raise Stop("Ein eigener Host-Eintrag in den Docker-Anpassungen lässt sich nicht übernehmen.") from error
        # Compose has to read exactly the additions and nothing else.
        with tempfile.TemporaryDirectory(prefix="featherpanel-check-") as directory:
            path = Path(directory) / "docker-compose.yml"
            path.write_text(content)
            result = self.rendered([path], content_env)
        found = updater.extra_hosts(result)
        for config in (result, new):
            for service in SERVICES:
                config["services"][service].pop("extra_hosts", None)
        if result != new or any(sorted(found[service]) != sorted(known[service] + hosts[service]) for service in SERVICES):
            raise RuntimeError("The extra hosts could not be added to the Compose file")
        return content, sorted({name for entries in hosts.values() for name, _ in entries})

    @staticmethod
    def published(container: dict) -> tuple[str, str]:
        """Address and port under which the panel is reachable now. An empty address means every address."""
        bindings = {(item.get("HostIp", ""), item["HostPort"])
                    for item in (container["HostConfig"].get("PortBindings") or {}).get("80/tcp") or []}
        others = [port for port in container["HostConfig"].get("PortBindings") or {} if port != "80/tcp"]
        if len(bindings) != 1 or others:
            raise Stop("Die Portfreigabe des Panels wurde angepasst. Das kann der Installer nicht sicher übernehmen.")
        address, port = bindings.pop()
        if not port.isdigit() or not 0 < int(port) < 65536:
            raise Stop(f"Der Port des Panels ({port or 'zufällig'}) kann nicht übernommen werden.")
        return address, port

    def new_environment(self) -> str:
        content = self.env_file.read_text() if self.env_file.is_file() else ""
        values = env_values(content)
        address, port = self.published(inspect(CONTAINERS["frontendv2"]))
        return with_values(content, {
            "DOCKER_UPDATER_TOKEN": values.get("DOCKER_UPDATER_TOKEN") or secrets.token_hex(32),
            "FEATHERPANEL_BIND_ADDRESS": f"[{address}]" if ":" in address else address,
            "FEATHERPANEL_PANEL_PORT": port,
            "FEATHERPANEL_IMAGE_TAG": self.tag,
        })

    def check_official(self) -> dict:
        """Everything that can stand in the way, without changing anything."""
        containers = {service: inspect(name) for service, name in CONTAINERS.items()}
        for service, container in containers.items():
            if container is None or not container["State"]["Running"]:
                raise Stop(f"Der Container {CONTAINERS[service]} läuft nicht. Dein Panel muss vor dem Umstieg vollständig laufen.\n"
                           "Aktualisiere oder starte es zuerst normal und führe den Installer dann noch einmal aus.")
        override = self.override()
        override_used = self.check_origin(containers, override)
        for service in ("backend", "frontendv2", "mcp"):
            health = (containers[service]["State"].get("Health") or {}).get("Status")
            if health != "healthy":
                raise Stop(f"Der Container {CONTAINERS[service]} ist noch nicht gesund (Status: {health}).\n"
                           "Warte ein paar Minuten und versuche es noch einmal. Bleibt es so, muss zuerst dieser Fehler behoben werden.")
        for service in SERVICES:
            image = containers[service]["Config"]["Image"]
            if not re.fullmatch(OFFICIAL_IMAGE_PATTERN.format(service), image):
                raise Stop(f"{CONTAINERS[service]} benutzt {image}. Umgestellt werden nur stabile offizielle Versionen, keine Dev-Versionen.")

        current = self.installed_version()
        if version_parts(current) > version_parts(UPSTREAM_VERSION):
            raise Stop(f"Installiert ist das offizielle FeatherPanel {current}. {self.tag} baut auf {UPSTREAM_VERSION} auf und ist damit älter.\n"
                       "Ein Umstieg wäre ein Rückschritt für die Datenbank. Warte auf eine neuere Version von ServerPanel.")
        if version_parts(current) < version_parts(OLDEST_OFFICIAL):
            raise Stop(f"Installiert ist das offizielle FeatherPanel {current}. Aktualisiere es zuerst normal auf {UPSTREAM_VERSION}.")

        content = self.env_file.read_text() if self.env_file.is_file() else ""
        new_content = self.new_environment()
        old = self.rendered([self.compose_file, *([override] if override else [])], content)
        new = self.rendered([self.source / "docker-compose.yml"], new_content)
        changed = self.customizations(old, new)
        if changed:
            files = f"docker-compose.yml oder {override.name}" if override else "docker-compose.yml"
            raise Stop(f"Es gibt eigene Anpassungen in {files}, oder die Datei ist veraltet. Das würde beim Umstieg verloren gehen:\n  "
                       + "\n  ".join(changed) + "\nAktualisiere das Panel zuerst normal. Eigene Anpassungen müssen vorher heraus.")
        for service, container in containers.items():
            self.check_container(service, container, new["services"][service])

        compose_content, hosts = self.new_compose(old, new, new_content)

        if self.migrations() is None:
            raise Stop("Die Datenbank des Panels antwortet nicht mit dem Passwort aus dem Container.")
        self.volume_mounts()
        try:
            self.encryption_key()
        except RuntimeError as error:
            raise Stop("In den Panel-Daten fehlt der Schlüssel der Datenbank (.env im Konfigurations-Volume).") from error
        if (subprocess.run(["pgrep", "-f", "docker-updater-run.sh|feathercli .*updat.* run"], stdout=subprocess.DEVNULL, check=False).returncode == 0):
            raise Stop("Gerade läuft ein Update des offiziellen Panels. Warte, bis es fertig ist.")
        if not service_active(OFFICIAL_UPDATER) and not free_port(9418, bridge_gateway()):
            raise Stop("Port 9418 ist von einem anderen Programm belegt. Er wird für den Updater gebraucht.")
        self.check_space()
        address, port = self.published(containers["frontendv2"])
        return {"version": current, "address": address, "port": port, "counts": self.counts(),
                "compose": compose_content, "hosts": hosts, "override": override.name if override else None, "override_used": override_used}

    @staticmethod
    def check_container(service: str, container: dict, target: dict) -> None:
        """The running container has to match the files, or passwords and data would get lost."""
        networks = set(container["NetworkSettings"]["Networks"])
        if networks != {"featherpanel_featherpanel_network"}:
            raise Stop(f"{CONTAINERS[service]} hängt an zusätzlichen Docker-Netzwerken ({', '.join(sorted(networks))}).\n"
                       "Diese Verbindung würde beim Umstieg verloren gehen.")
        if service != "frontendv2" and container["HostConfig"].get("PortBindings"):
            raise Stop(f"{CONTAINERS[service]} veröffentlicht einen eigenen Port. Das würde beim Umstieg verloren gehen.")
        mounted = {item["Destination"]: item.get("Name") or item["Source"] for item in container["Mounts"]}
        expected = {item["target"]: f"featherpanel_{item['source']}" if item["type"] == "volume" else item["source"]
                    for item in target.get("volumes", [])}
        # Images may declare further anonymous volumes; those never held panel data.
        anonymous = re.compile(r"[0-9a-f]{64}")
        mounted = {path: name for path, name in mounted.items() if path in expected or not anonymous.fullmatch(name)}
        if mounted != expected:
            different = sorted(path for path in mounted.keys() | expected.keys() if mounted.get(path) != expected.get(path))
            raise Stop(f"Die Datenablage von {CONTAINERS[service]} weicht ab: {', '.join(different)}\n"
                       "Aktualisiere das Panel zuerst normal und führe den Installer dann noch einmal aus.")
        actual = environment(container)
        for name, value in (target.get("environment") or {}).items():
            if re.search("PASSWORD|DATABASE|_USER|REDIS_URL|DB_", name) and name in actual and actual[name] != (value or ""):
                raise Stop(f"Der Wert von {name} in {ROOT / '.env'} passt nicht zum laufenden {CONTAINERS[service]}.\n"
                           "Mit dem falschen Wert käme das Panel nicht mehr an seine Daten.")

    def encryption_key(self) -> str:
        path = self.volume_mounts().get("featherpanel_featherpanel_config", Path("/nonexistent")) / ".env"
        key = env_values(path.read_text()).get("DATABASE_ENCRYPTION_KEY") if path.is_file() else None
        if not key:
            raise RuntimeError("The panel has no database encryption key")
        return key

    def counts(self) -> dict[str, int]:
        query = "SHOW TABLES LIKE 'featherpanel\\_%'"
        tables = set(self.sql(query).splitlines())
        return {name: int(self.sql(f"SELECT COUNT(*) FROM featherpanel_{name}"))
                for name in COUNTED if f"featherpanel_{name}" in tables}

    def sql(self, statement: str) -> str:
        return run(self.mysql() + [
            'exec mariadb -N -B -u root -p"$MARIADB_ROOT_PASSWORD" "$MARIADB_DATABASE" -e "$0"', statement])

    def check_space(self) -> None:
        self.backup_root.parent.mkdir(parents=True, exist_ok=True)
        size = sum(int(run(["du", "-sb", str(mount)]).split()[0]) for mount in self.volume_mounts().values())
        size += int(run(["docker", "exec", CONTAINERS["mysql"], "du", "-sb", "/var/lib/mysql"]).split()[0])
        docker_root = Path(run(["docker", "info", "--format", "{{.DockerRootDir}}"]))
        images = 0 if self.images_present() else IMAGE_SPACE
        # Backup under /var/www, a possible way back and the images under Docker's directory.
        needs = {ROOT: size + 1024 ** 3, docker_root: size + images}
        if os.stat(ROOT).st_dev == os.stat(docker_root).st_dev:
            needs = {ROOT: sum(needs.values())}
        for path, needed in needs.items():
            free = shutil.disk_usage(path).free
            if free < needed:
                raise Stop(f"Zu wenig freier Speicherplatz unter {path}: {needed / 1024 ** 3:.1f} GB werden gebraucht, "
                           f"{free / 1024 ** 3:.1f} GB sind frei.")

    # --- Images -----------------------------------------------------------------

    def images_present(self) -> bool:
        try:
            self.check_local_images(self.tag)
            return True
        except RuntimeError:
            return False

    def fetch_images(self) -> None:
        if not (self.skip_pull and self.images_present()):
            try:
                for service in SERVICES:
                    say(f"  lade {service} ...")
                    run(["docker", "pull", "--quiet", FORK_IMAGE.format(service, self.tag)])
            except RuntimeError as pull_error:
                say("  Die Container-Registry liefert die Images nicht. Ich lade sie aus dem GitHub-Release ...")
                try:
                    self.backup_root.mkdir(mode=0o700, parents=True, exist_ok=True)
                    self.load_release_images(self.tag)
                except Exception as asset_error:
                    raise RuntimeError(f"Die Images lassen sich nicht laden: {pull_error} | {asset_error}") from asset_error
        version = self.image_version(FORK_IMAGE.format("backend", self.tag))
        if version != self.tag:
            raise RuntimeError(f"Das geladene Image enthält {version} statt {self.tag}")

    @staticmethod
    def image_migrations(image: str) -> set[str]:
        return set(run(["docker", "run", "--rm", "--network", "none", "--entrypoint", "ls", image,
                        "/var/www/html/storage/migrations"]).split())

    # --- The move ---------------------------------------------------------------

    def adopt(self) -> None:
        self.backup_root.mkdir(mode=0o700, parents=True, exist_ok=True)
        with (self.backup_root / "update.lock").open("w") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            entry = self.new_record("adopt", "official", self.tag)

            def step(name: str, text: str) -> None:
                entry["step"] = name
                self.store_record(entry)
                say(text)

            step("prepare", "[1/5] Prüfe das Panel noch einmal ...")
            changed = False
            try:
                facts = self.check_official()
                entry["from"] = facts["version"]
                step("download", "[2/5] Lade die neuen Images. Das Panel läuft dabei weiter ...")
                self.fetch_images()
                official = run(["docker", "inspect", "--format", "{{.Image}}", CONTAINERS["backend"]])
                unknown = self.image_migrations(official) - self.image_migrations(FORK_IMAGE.format("backend", self.tag))
                if unknown:
                    raise Stop("Das offizielle Panel hat neuere Datenbank-Änderungen, die diese Version nicht kennt:\n  "
                               + "\n  ".join(sorted(unknown)))
                environment_file = self.new_environment()
                key = self.encryption_key()

                # From here on the panel is offline.
                entry["images"] = {service: [container["Config"]["Image"], container["Image"]]
                                   for service in SERVICES for container in [inspect(CONTAINERS[service])]}
                # Also when it is just restarting, so that it neither interferes nor is missing after a way back.
                entry["official_updater"] = service_active(OFFICIAL_UPDATER) or service_enabled(OFFICIAL_UPDATER)
                entry["files"] = [name for name in ("docker-compose.yml", ".env") if (ROOT / name).is_file()]
                step("backup", "[3/5] Halte das Panel an und sichere Datenbank und Dateien. Gameserver laufen weiter ...")
                if entry["official_updater"]:
                    run(["systemctl", "stop", OFFICIAL_UPDATER])
                if ".env" not in entry["files"]:
                    self.env_file.touch(mode=0o600)
                run(self.compose() + ["stop", *SERVICES, "redis"])
                counts, before = self.counts(), self.migrations()
                backup = self.backup(facts["version"])
                entry["backup"] = backup.name
                if facts["override"]:
                    # Its settings are in the new file. Under its old name Compose would still read it.
                    entry["override"] = {"name": facts["override"], "used": facts["override_used"],
                                         "kept": f"{facts['override']}.vor-umstieg-{backup.name[:8]}"}

                step("switch", f"[4/5] Starte {self.tag}. Der erste Start passt die Datenbank an und dauert ein paar Minuten ...")
                changed = True
                self.write_file(self.compose_file, facts["compose"].encode(), 0o644)
                self.write_file(self.env_file, environment_file.encode(), 0o600)
                if facts["override"]:
                    (ROOT / entry["override"]["name"]).rename(ROOT / entry["override"]["kept"])
                run(self.compose() + ["start", "redis"])
                run(self.compose() + ["up", "-d", "--no-build", "--no-deps", "--pull", "never", *SERVICES])
                self.wait_healthy(self.tag, "ghcr.io/juli22292/")

                say("[5/5] Prüfe, ob alles angekommen ist ...")
                self.check_result(facts, counts, key)
                after = self.migrations()
                entry["migrations"] = sorted(after - before) if before is not None and after is not None else None
            except BaseException as error:
                entry["error"] = str(error)[-1500:]
                entry["harmless"] = entry["step"] in ("prepare", "download")
                say(f"\nDer Umstieg hat nicht geklappt: {entry['error']}")
                self.go_back(entry, changed)
                raise
            entry["result"] = "success"
            entry["finished_at"] = datetime.now(timezone.utc).isoformat()
            self.store_record(entry)
        # The updater's own installer takes the same lock.
        entry["warnings"] = self.install_updater()
        self.store_record(entry)

    def check_result(self, facts: dict, counts: dict[str, int], key: str) -> None:
        now = self.counts()
        lost = [name for name, count in counts.items() if now.get(name, 0) < count]
        if lost:
            raise RuntimeError(f"In diesen Tabellen fehlen Einträge: {', '.join(lost)}")
        if self.encryption_key() != key:
            raise RuntimeError("Der Schlüssel der Datenbank hat sich geändert")
        if self.published(inspect(CONTAINERS["frontendv2"])) != (facts["address"], facts["port"]):
            raise RuntimeError("Das Panel ist nicht mehr unter derselben Adresse erreichbar")
        host = facts["address"] or "127.0.0.1"
        host = "127.0.0.1" if host == "0.0.0.0" else "[::1]" if host == "::" else f"[{host}]" if ":" in host else host
        self.check_http(f"http://{host}:{facts['port']}")

    @staticmethod
    def check_http(base: str) -> None:
        opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
        for path in ("/", "/api/system/settings"):
            for attempt in range(20):
                try:
                    with opener.open(base + path, timeout=15) as response:
                        if response.status == 200:
                            break
                except (OSError, urllib.error.URLError) as error:
                    problem = error
                if attempt == 19:
                    raise RuntimeError(f"Das Panel antwortet nicht unter {base}{path}: {problem}")
                time.sleep(3)

    def wait_healthy(self, version: str, prefix: str, minutes: int = 12) -> None:
        end = time.monotonic() + minutes * 60
        while time.monotonic() < end:
            try:
                states = {service: inspect(CONTAINERS[service]) for service in SERVICES}
                if (all(state and state["Config"]["Image"].startswith(prefix) and state["State"]["Status"] == "running"
                        and (state["State"].get("Health") or {"Status": "healthy"})["Status"] == "healthy"
                        for state in states.values()) and self.installed_version() == version):
                    return
            except RuntimeError:
                pass
            time.sleep(3)
        log = subprocess.run(["docker", "logs", "--tail", "15", CONTAINERS["backend"]], check=False, text=True,
                             stdout=subprocess.PIPE, stderr=subprocess.STDOUT).stdout
        raise RuntimeError(f"Das Panel {version} ist nach {minutes} Minuten nicht bereit. Letzte Meldungen:\n{log.strip()[-900:]}")

    def go_back(self, entry: dict, changed: bool) -> None:
        """Bring the official panel back. What has to be undone depends on how far the move came."""
        try:
            if entry["step"] in ("backup", "switch"):
                say("Ich stelle dein bisheriges Panel wieder her ...")
                if changed:
                    self.return_to_official(entry)
                else:
                    # Docker may still be busy with the interrupted stop; starting only works once that has ended.
                    run(self.compose() + ["stop", *SERVICES, "redis"])
                    run(self.compose() + ["start", "redis", *SERVICES])
                if ".env" not in entry["files"]:
                    self.env_file.unlink(missing_ok=True)
                self.wait_healthy(entry["from"], "ghcr.io/mythicalltd/")
                if entry.get("official_updater"):
                    run(["systemctl", "start", OFFICIAL_UPDATER])
                say("Dein bisheriges Panel läuft wieder, mit allen Daten.")
            entry["result"] = "failed"
        except Exception as second:
            entry["result"] = "broken"
            entry["error"] = f"{entry.get('error', '')} | Rückweg: {second}"[-2000:]
            say(f"Auch der Rückweg hat nicht geklappt: {second}")
            raise
        finally:
            entry["finished_at"] = datetime.now(timezone.utc).isoformat()
            self.store_record(entry)

    def return_to_official(self, entry: dict) -> None:
        directory = self.backup_root / entry["backup"]
        names = run(["docker", "ps", "--all", "--format", "{{.Names}}"]).splitlines()
        for service in SERVICES:
            if CONTAINERS[service] in names:
                run(["docker", "rm", "--force", CONTAINERS[service]])
        shutil.copy2(directory / "docker-compose.yml", self.compose_file)
        shutil.copy2(directory / "panel.env", self.env_file)
        official = self.compose()
        override = entry.get("override")
        if override:
            if (ROOT / override["kept"]).exists():
                (ROOT / override["kept"]).rename(ROOT / override["name"])
            if override["used"]:
                official += ["-f", str(ROOT / override["name"])]
        run(self.compose() + ["stop", "redis"])
        for _ in range(60):
            if self.migrations() is not None:
                break
            time.sleep(2)
        self.restore_data(directory)
        for reference, identifier in entry["images"].values():
            run(["docker", "tag", identifier, reference])
        run(self.compose() + ["start", "redis"])
        run(official + ["up", "-d", "--no-build", "--no-deps", "--pull", "never", *SERVICES])

    def recover(self) -> None:
        """After a reboot or crash in the middle of a move."""
        with (self.backup_root / "update.lock").open("w") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            entry = self.records()[0]
            say("Der letzte Umstieg wurde unterbrochen.")
            entry["error"] = "Der Umstieg wurde unterbrochen, zum Beispiel durch einen Neustart des Servers."
            self.go_back(entry, entry["step"] == "switch")

    def install_updater(self) -> list[str]:
        """The panel already runs; a problem here is reported and does not undo anything."""
        try:
            if (Path("/etc/systemd/system") / OFFICIAL_UPDATER).exists() or service_active(OFFICIAL_UPDATER):
                run(["systemctl", "disable", "--now", OFFICIAL_UPDATER])
            run(["bash", str(self.source / "install.sh"), str(self.compose_file), str(self.env_file)])
            url = f"http://{bridge_gateway()}:9418/health"
            opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
            for _ in range(20):
                try:
                    with opener.open(url, timeout=3) as response:
                        if json.load(response).get("service") == "featherpanel-fork-updater":
                            return []
                except (OSError, ValueError):
                    pass
                time.sleep(1)
            raise RuntimeError("Er antwortet nicht")
        except Exception as error:
            return [f"Der Updater ist nicht eingerichtet: {str(error)[-400:]}\n"
                    "Das Panel läuft trotzdem. Führe den Installer noch einmal aus, um das nachzuholen."]

    # --- New installation ---------------------------------------------------------

    def install_new(self, address: str, port: str) -> None:
        say("[1/3] Lade die Images. Das dauert ein paar Minuten ...")
        self.fetch_images()
        for image in ("mariadb:latest", "redis:latest"):
            if subprocess.run(["docker", "image", "inspect", image], check=False, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode:
                run(["docker", "pull", "--quiet", image])
        ROOT.mkdir(parents=True, exist_ok=True)
        self.write_file(self.env_file, with_values("", {
            "FEATHERPANEL_IMAGE_TAG": self.tag, "FEATHERPANEL_BIND_ADDRESS": address, "FEATHERPANEL_PANEL_PORT": port,
            "MARIADB_DATABASE": "featherpanel", "MARIADB_USER": "featherpanel",
            **{name: secrets.token_hex(24) for name in ("MARIADB_ROOT_PASSWORD", "MARIADB_PASSWORD", "REDIS_PASSWORD")},
            "DOCKER_UPDATER_TOKEN": secrets.token_hex(32),
        }).encode(), 0o600)
        self.write_file(self.compose_file, (self.source / "docker-compose.yml").read_bytes(), 0o644)
        self.start_installed()

    def start_installed(self) -> None:
        """Also finishes an installation that was interrupted."""
        tag = self.image_tag()
        say("[2/3] Starte das Panel. Der erste Start dauert ein paar Minuten ...")
        run(self.compose() + ["up", "-d", "--no-build"])
        self.wait_healthy(tag, "ghcr.io/juli22292/")
        values = env_values(self.env_file.read_text())
        self.check_http(f"http://{values.get('FEATHERPANEL_BIND_ADDRESS') or '127.0.0.1'}:{values.get('FEATHERPANEL_PANEL_PORT') or DEFAULT_PORT}")
        say("[3/3] Richte den Updater ein ...")
        for warning in self.install_updater():
            say(f"Hinweis: {warning}")

    # --- Output ---------------------------------------------------------------------

    def activation(self) -> None:
        """Print the installation ID the provider needs for a key."""
        try:
            output = re.sub(r"\x1b\[[0-9;]*m|[&§][0-9a-fk-or]", "", run(["docker", "exec", CONTAINERS["backend"], "php", "cli", "license", "status"]))
        except RuntimeError:
            output = ""
        if re.search(r"Status: activated", output):
            return
        identifier = re.search(r"FP-[0-9A-F]{4}(-[0-9A-F]{4}){3}", output)
        say("\nAls Nächstes: Das Panel ist gesperrt, bis ein Aktivierungsschlüssel eingetragen ist.")
        if identifier:
            say(f"  1. Schicke diese Installations-ID an deinen Anbieter:  {identifier.group(0)}")
        else:
            say("  1. Melde dich als Administrator im Panel an und schicke die angezeigte Installations-ID an deinen Anbieter.")
        say("  2. Melde dich als Administrator im Panel an und trage dort den Schlüssel ein, den du bekommst.")


# --- The unit that carries out the move --------------------------------------------

def start_unit(tag: str, skip_pull: bool, source: Path) -> None:
    if STAGE.exists():
        shutil.rmtree(STAGE)
    STAGE.mkdir(mode=0o700, parents=True)
    for name in FILES:
        shutil.copyfile(source / name, STAGE / name)
    options = f"--tag {tag}" + (" --skip-pull" if skip_pull else "")
    log = ROOT / "fork-update-backups/installer.log"
    log.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
    log.write_text("")
    os.chmod(log, 0o600)
    UNIT_FILE.write_text(f"""[Unit]
Description=Move of the official FeatherPanel to ServerPanel
After=docker.service network-online.target
Wants=network-online.target
Requires=docker.service

[Service]
Type=exec
Environment=HOME=/root PYTHONUNBUFFERED=1 PYTHONDONTWRITEBYTECODE=1
ExecStart=/usr/bin/python3 {STAGE}/installer.py --run-unit {options}
StandardOutput=append:{log}
StandardError=append:{log}
TimeoutStopSec=30min
KillMode=mixed

[Install]
WantedBy=multi-user.target
""")
    run(["systemctl", "daemon-reload"])
    # Enabled until the move has ended: after a reboot in between the unit starts again and goes back.
    run(["systemctl", "enable", UNIT])
    run(["systemctl", "start", UNIT])


def run_unit(installer: Installer) -> int:
    # A shutdown request does not interrupt a move; systemd waits for TimeoutStopSec.
    for number in (signal.SIGTERM, signal.SIGINT, signal.SIGHUP):
        signal.signal(number, signal.SIG_IGN)
    # The unit may start a second time when the machine stops before it is disabled. It must not move twice.
    started = STAGE / "started"
    try:
        entry = next(iter(installer.records()), {})
        if installer.unfinished():
            installer.recover()
        elif not started.exists():
            started.touch()
            installer.adopt()
        elif entry.get("action") == "adopt" and entry["result"] == "success" and "warnings" not in entry:
            entry["warnings"] = installer.install_updater()
            installer.store_record(entry)
        return 0
    except BaseException as error:
        print(f"{type(error).__name__}: {error}", file=sys.stderr, flush=True)
        return 1
    finally:
        entry = next(iter(installer.records()), {})
        if entry.get("result") != "running":
            subprocess.run(["systemctl", "disable", UNIT], check=False, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            UNIT_FILE.unlink(missing_ok=True)
            shutil.rmtree(STAGE, ignore_errors=True)


def follow_unit() -> None:
    """Show the unit's output until it ends. Leaving this view does not stop the move."""
    log = ROOT / "fork-update-backups/installer.log"
    with log.open(encoding="utf-8", errors="replace") as stream:
        try:
            while True:
                active = subprocess.run(["systemctl", "show", "--property=ActiveState", "--value", UNIT], check=False,
                                        stdout=subprocess.PIPE, text=True).stdout.strip() in ("active", "activating", "deactivating")
                text = stream.read()
                if text:
                    print(text, end="", flush=True)
                elif not active:
                    return
                time.sleep(1)
        except KeyboardInterrupt:
            say(f"\nDer Umstieg läuft im Hintergrund weiter. Führe den Installer noch einmal aus, um wieder zuzusehen.\nProtokoll: {log}")
            raise SystemExit(130)


def report(installer: Installer) -> int:
    entry = next(iter(installer.records()), None)
    if entry is None or entry["action"] != "adopt" or entry["result"] == "running":
        say("\nDer Umstieg ist unerwartet abgebrochen. Führe den Installer noch einmal aus, dann räumt er auf.")
        return 1
    if entry["result"] == "success":
        say(f"\nFertig. Dein Panel läuft jetzt mit {entry['to']}, unter derselben Adresse wie vorher.")
        say(f"Sicherung des alten Stands: {installer.backup_root / entry['backup']}")
        for warning in entry.get("warnings", []):
            say(f"Hinweis: {warning}")
        installer.activation()
        say("\nUpdates kommen ab jetzt im Panel unter Admin > System Updates. Benutze den offiziellen Installer nicht mehr.")
        return 0
    if entry["result"] == "failed":
        say("\nEs wurde nichts umgestellt. Dein bisheriges Panel ist unverändert." if entry.get("harmless")
            else "\nDein bisheriges Panel ist wieder da. Schicke deinem Anbieter die Meldung oben.")
        return 1
    say("\nACHTUNG: Das Panel ist gerade offline. Lösche nichts und schicke deinem Anbieter dieses Protokoll:\n"
        f"  {installer.backup_root / 'installer.log'}\nDie vollständige Sicherung liegt unter {installer.backup_root / entry.get('backup', '')}")
    return 1


# --- What the operator sees -----------------------------------------------------------

def ask_address(assume_yes: bool, local_only: bool, port: str | None) -> tuple[str, str]:
    if port is not None and not (port.isdigit() and 0 < int(port) < 65536):
        raise Stop("Der Port muss eine Zahl zwischen 1 und 65535 sein.")
    if port is not None and not free_port(int(port)):
        raise Stop(f"Port {port} ist schon belegt.")
    if port is None:
        port = str(DEFAULT_PORT)
        while not free_port(int(port)):
            if assume_yes:
                raise Stop(f"Port {port} ist schon belegt. Gib mit --port einen anderen an.")
            answer = ask(f"Port {port} ist belegt. Welchen Port soll das Panel benutzen? ")
            if answer.isdigit() and 1024 <= int(answer) < 65536:
                port = answer
            else:
                say("Bitte eine Zahl zwischen 1024 und 65535 eingeben.")
    if local_only:
        return "127.0.0.1", port
    say(f"Das Panel kann direkt unter http://DEINE-SERVER-IP:{port} erreichbar sein.\n"
        "Mit Nein ist es nur auf diesem Server selbst erreichbar, zum Beispiel für einen Reverse Proxy.")
    return ("" if confirm("Direkt erreichbar machen?", assume_yes) else "127.0.0.1"), port


def handle_fork(installer: Installer, assume_yes: bool) -> int:
    config = UPDATER_DIR / "config.json"
    say("Auf diesem Server läuft diese Version schon. Am Panel ändere ich nichts.")
    say("Neue Versionen installierst du im Panel unter Admin > System Updates.")
    if config.is_file():
        current = UPDATER_DIR / "updater.py"
        if current.is_file() and current.read_bytes() == (installer.source / "updater.py").read_bytes() and service_active(FORK_UPDATER):
            say("Der Updater ist aktuell.")
        elif confirm("Der Updater auf diesem Server ist veraltet oder läuft nicht. Jetzt erneuern?", assume_yes):
            run(["bash", str(installer.source / "install.sh"), "--renew"])
            say("Der Updater ist erneuert.")
    else:
        labels = inspect(CONTAINERS["backend"])["Config"].get("Labels") or {}
        compose_file = Path(labels.get("com.docker.compose.project.config_files", ""))
        env_file = Path(labels.get("com.docker.compose.project.environment_file") or compose_file.parent / ".env")
        if labels.get("com.docker.compose.project") != "featherpanel" or not compose_file.is_file() or not env_file.is_file():
            raise Stop("Der Updater fehlt, und ich kann die Compose-Datei nicht eindeutig zuordnen.\n"
                       "Richte ihn nach docs/updates.md von Hand ein.")
        installer.compose_file, installer.env_file = compose_file, env_file
        if confirm("Der Updater fehlt noch. Jetzt einrichten?", assume_yes):
            if "DOCKER_UPDATER_TOKEN" not in env_values(env_file.read_text()):
                raise Stop("In der Konfiguration fehlt DOCKER_UPDATER_TOKEN. Richte den Updater nach docs/updates.md ein.")
            # Also finishes an installation whose first start was interrupted.
            installer.start_installed()
    installer.activation()
    return 0


def handle_official(installer: Installer, arguments: argparse.Namespace) -> int:
    say("Gefunden: das offizielle FeatherPanel. Ich prüfe, ob es sich umstellen lässt. Dabei ändert sich nichts ...")
    facts = installer.check_official()
    counts = facts["counts"]
    own = ""
    if facts["hosts"]:
        own += f"\n  - Übernommen:    deine Host-Einträge {', '.join(facts['hosts'])}"
    if facts["override"]:
        own += f"\n  - Umbenannt:     {facts['override']}, die Datei wird danach nicht mehr gebraucht"
    say(f"""
Alles passt. Das passiert beim Umstieg:
  - Version:       offizielles {facts['version']} wird zu {installer.tag}
  - Bleibt:        {counts.get('users', 0)} Benutzer, {counts.get('servers', 0)} Server, {counts.get('nodes', 0)} Nodes, alle Einstellungen, Port {facts['port']}{own}
  - Offline:       das Panel für etwa 5 bis 10 Minuten. Gameserver laufen weiter.
  - Sicherung:     vollständig unter {installer.backup_root}
  - Bei Fehlern:   dein bisheriges Panel kommt automatisch zurück.
  - Danach:        Das Panel ist gesperrt, bis der Schlüssel deines Anbieters eingetragen ist.
  - Datenschutz:   Das Panel meldet deinem Anbieter stündlich Installations-ID, Schlüssel, Version und die IP des Servers.
""")
    if arguments.check:
        say("Das war nur die Prüfung. Es wurde nichts geändert.")
        return 0
    if not arguments.yes and ask("Tippe JA, um den Umstieg zu starten: ").upper() != "JA":
        say("Abgebrochen. Es wurde nichts geändert.")
        return 1
    start_unit(installer.tag, arguments.skip_pull, installer.source)
    say("Der Umstieg läuft. Er läuft auch weiter, wenn die Verbindung abbricht.\n")
    follow_unit()
    return report(installer)


def interactive(installer: Installer, arguments: argparse.Namespace) -> int:
    say(f"ServerPanel-Installer {installer.tag}\n")
    if platform.machine() != "x86_64":
        raise Stop(f"Es gibt nur Images für 64-Bit-Intel/AMD-Server, dieser hier ist {platform.machine()}.")
    if service_active(UNIT):
        say("Hier läuft schon ein Umstieg. Ich zeige dir den Stand:\n")
        follow_unit()
        return report(installer)
    if installer.unfinished():
        if arguments.check:
            raise Stop("Ein früherer Umstieg wurde unterbrochen. Starte den Installer ohne --pruefen, dann stellt er dein Panel wieder her.")
        say("Ein früherer Umstieg wurde unterbrochen. Ich bringe zuerst dein bisheriges Panel zurück.\n")
        start_unit(installer.tag, arguments.skip_pull, installer.source)
        follow_unit()
        return report(installer)
    state = installer.detect()
    if state == "official":
        return handle_official(installer, arguments)
    if arguments.check:
        say({"new": "Hier ist noch kein FeatherPanel installiert. Eine Neuinstallation ist möglich.",
             "resume": "Hier liegt eine angefangene Installation. Ohne --pruefen wird sie fertiggestellt.",
             "fork": "Auf diesem Server läuft diese Version schon."}[state])
        return 0
    if state == "fork":
        return handle_fork(installer, arguments.yes)
    if state == "resume":
        say("Hier liegt eine angefangene Installation. Ich stelle sie fertig.")
        installer.start_installed()
    else:
        say("Hier ist noch kein FeatherPanel installiert. Ich installiere es neu.\n")
        ROOT.parent.mkdir(parents=True, exist_ok=True)
        if shutil.disk_usage(ROOT.parent).free < IMAGE_SPACE + 2 * 1024 ** 3:
            raise Stop("Zu wenig freier Speicherplatz. Für das Panel werden mindestens 8 GB gebraucht.")
        if service_active(OFFICIAL_UPDATER) or service_active(FORK_UPDATER):
            raise Stop("Hier läuft noch der Updater eines früheren Panels. Entferne zuerst die alte Installation vollständig.")
        address, port = ask_address(arguments.yes, arguments.local, arguments.port)
        if not confirm("Jetzt installieren?", arguments.yes):
            say("Abgebrochen. Es wurde nichts geändert.")
            return 1
        installer.install_new(address, port)
    values = env_values(installer.env_file.read_text())
    host = values.get("FEATHERPANEL_BIND_ADDRESS") or "DEINE-SERVER-IP"
    say(f"\nFertig. Das Panel läuft unter http://{host}:{values.get('FEATHERPANEL_PANEL_PORT', DEFAULT_PORT)}")
    say("Registriere dich dort sofort: Das erste Konto wird Administrator.")
    installer.activation()
    return 0


def main() -> int:
    parser = argparse.ArgumentParser(prog="install.sh", description="Installiert ServerPanel oder stellt ein offizielles FeatherPanel darauf um.")
    parser.add_argument("--tag", required=True, help=argparse.SUPPRESS)
    parser.add_argument("--skip-pull", action="store_true", help=argparse.SUPPRESS)
    parser.add_argument("--run-unit", action="store_true", help=argparse.SUPPRESS)
    parser.add_argument("--pruefen", dest="check", action="store_true", help="nur prüfen, nichts ändern")
    parser.add_argument("--ja", dest="yes", action="store_true", help="alle Rückfragen mit Ja beantworten")
    parser.add_argument("--port", help="Port einer Neuinstallation (Standard: 4831)")
    parser.add_argument("--nur-lokal", dest="local", action="store_true", help="Neuinstallation nur auf diesem Server selbst erreichbar machen")
    arguments = parser.parse_args()
    # Compose prefers variables of the shell over the .env file.
    for name in list(os.environ):
        if name.startswith(("FEATHERPANEL_", "MARIADB_", "REDIS_", "COMPOSE_", "DOCKER_UPDATER_", "UPDATE_REPOSITORY")):
            del os.environ[name]
    installer = Installer(arguments.tag, arguments.skip_pull)
    if arguments.run_unit:
        return run_unit(installer)
    try:
        return interactive(installer, arguments)
    except Stop as reason:
        say(f"\n{reason}\n\nEs wurde nichts geändert.")
    except KeyboardInterrupt:
        say("\nAbgebrochen.")
    except (RuntimeError, OSError, subprocess.CalledProcessError) as error:
        say(f"\nFehler: {error}\n\nDu kannst den Installer gefahrlos noch einmal ausführen.")
    return 1


if __name__ == "__main__":
    sys.exit(main())
