#!/usr/bin/env python3
"""End-to-end check of install.sh on a disposable machine with root, systemd and Docker.

    sudo python3 installer_check.py move <official version> [--local-images] [--own-settings] [--quick] [--round-trip]
    sudo python3 installer_check.py new [--without-docker]

"move" installs an official FeatherPanel, checks what the installer refuses, lets moves fail and
stop halfway, and then moves the panel to this checkout. "new" checks a new installation.
The images of this checkout must be loaded. It refuses to run where a panel is already installed.
"""

from __future__ import annotations

import hashlib
import json
import shutil
import subprocess
import sys
import time
import urllib.request
from pathlib import Path

HERE = Path(__file__).resolve().parent
SOURCE = HERE.parent.parent
sys.path.insert(0, str(HERE))
sys.dont_write_bytecode = True

import installer  # noqa: E402
from official_switch_check import MARKER, OFFICIAL_SERVICE, FORK_SERVICE, active, expect, healthy, image, panel, setting, sh, sql, wait  # noqa: E402

ROOT = installer.ROOT
PORT = "4839"
OVERRIDE = ROOT / "docker-compose.override.yml"
OWN_HOSTS = {"node.example.org": "192.0.2.7", "node-v6.example.org": "2001:db8::7"}
# Written by hand on a real server: mostly settings that are official by now, and host names of the nodes.
OWN_SETTINGS = """services:
  mysql:
    healthcheck:
      test: ["CMD-SHELL", "mariadb-admin ping -h localhost -u root -p\\"$$MARIADB_ROOT_PASSWORD\\""]
      timeout: 20s
      retries: 10

  redis:
    environment:
      REDIS_PASSWORD: ${REDIS_PASSWORD:-featherpanel_redis}

  backend:
    extra_hosts:
      - "host.docker.internal:host-gateway"
      - "node.example.org:192.0.2.7"
      - "node-v6.example.org:2001:db8::7"

  frontendv2:
    ports: !override
      - "${FEATHERPANEL_BIND_ADDRESS:-127.0.0.1}:${FEATHERPANEL_PANEL_PORT:-4831}:80"
"""


def tag() -> str:
    constants = (SOURCE / "backend/boot/constants.php").read_text()
    return installer.updater.INSTALLED_VERSION_PATTERN.search(constants).group(1)


def install(*options: str, success: bool = True) -> str:
    # The same way as "curl | sudo bash": the script arrives on standard input.
    with (SOURCE / "install.sh").open() as script:
        result = subprocess.run(["env", f"FEATHERPANEL_INSTALLER_SOURCE={SOURCE}", "bash", "-s", "--", *options],
                                stdin=script, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True, check=False)
    print("    | " + result.stdout.strip().replace("\n", "\n    | "), flush=True)
    if (result.returncode == 0) != success:
        raise AssertionError(f"install.sh {' '.join(options)} ended with {result.returncode}")
    return result.stdout


def compose(*arguments: str) -> str:
    """Like "docker compose" by hand in the panel's directory, which also reads an override file."""
    files = ["-f", str(ROOT / "docker-compose.yml"), *(["-f", str(OVERRIDE)] if OVERRIDE.exists() else [])]
    return sh("docker", "compose", "--project-directory", str(ROOT), *files, *arguments)


def own_hosts() -> bool:
    # /etc/hosts would leave out the IPv6 address on machines without IPv6.
    entries = json.loads(sh("docker", "inspect", "--format", "{{json .HostConfig.ExtraHosts}}", "featherpanel_backend")) or []
    return {f"{name}:{address}" for name, address in OWN_HOSTS.items()} <= set(entries)


def data() -> str:
    """The checksum of every official table, without the ones the panel's own hourly tasks write to."""
    volatile = {"featherpanel_migrations", "featherpanel_timed_tasks", "featherpanel_settings", "featherpanel_mail_templates",
                "featherpanel_mail_components", "featherpanel_activity", "featherpanel_cron_logs"}
    tables = [name for name in OFFICIAL_TABLES if name not in volatile]
    rows = "\n".join(f"SELECT '{name}', COUNT(*) FROM {name};" for name in tables)
    return sql(rows + """
        SELECT uuid, username, email, password, remember_token FROM featherpanel_users ORDER BY id;
        SELECT name, value FROM featherpanel_settings WHERE name = 'app_support_url';
        SELECT name, subject, body FROM featherpanel_mail_templates WHERE subject = 'Eigener Betreff' ORDER BY name;""")


def state() -> tuple:
    """Files, containers and services, to see that nothing at all was changed."""
    files = {str(path): hashlib.sha256(path.read_bytes()).hexdigest() for path in ROOT.glob("*") if path.is_file()}
    files.update({".env": hashlib.sha256((ROOT / ".env").read_bytes()).hexdigest()})
    return files, sh("docker", "ps", "--all", "--no-trunc", "--format", "{{.ID}} {{.Names}} {{.State}}"), active(OFFICIAL_SERVICE), active(FORK_SERVICE)


def official_runs(message: str, before: str) -> None:
    expect(healthy() and all(image(name).startswith("ghcr.io/mythicalltd/") for name in ("backend", "frontendv2", "mcp", "async_runner")), message)
    expect(data() == before, "no data was lost")
    expect(setting("app_support_url") == MARKER, "encrypted settings are readable")
    expect(active(OFFICIAL_SERVICE) and not active(FORK_SERVICE), "the official updater runs")
    expect(not installer.UNIT_FILE.exists() and not installer.STAGE.exists(), "the installer left no service behind")


def install_official(version: str, local_images: bool, own_settings: bool) -> None:
    ROOT.mkdir(parents=True)
    if not local_images:
        for service in installer.SERVICES:
            source = f"ghcr.io/mythicalltd/featherpanel-{service}"
            sh("docker", "pull", "--quiet", f"{source}:{version}")
            sh("docker", "tag", f"{source}:{version}", f"{source}:latest")
    base = f"https://raw.githubusercontent.com/MythicalLTD/FeatherPanel/{version}"
    for name, target in (("docker-compose.yml", ROOT / "docker-compose.yml"), ("installer/install.bash", Path("/tmp/official-install.bash"))):
        with urllib.request.urlopen(f"{base}/{name}", timeout=60) as response:
            target.write_bytes(response.read())
    (ROOT / ".install_mode").write_text("docker\n")
    (ROOT / ".env").write_text('# Eigene Zeile\nMARIADB_ROOT_PASSWORD="check-root"\nMARIADB_PASSWORD="check-panel"\nREDIS_PASSWORD="check-redis"\n'
                               f'DOCKER_UPDATER_TOKEN="check-token-0123456789"\nFEATHERPANEL_PANEL_PORT={PORT}\n')
    (ROOT / ".env").chmod(0o600)
    if own_settings:
        with (ROOT / ".env").open("a") as stream:
            stream.write("FEATHERPANEL_BIND_ADDRESS=0.0.0.0\n")
        OVERRIDE.write_text(OWN_SETTINGS)
        # The database container is older than the rest and comes from another file of the project.
        other = ROOT / "docker-compose.v2.git.yml"
        with urllib.request.urlopen(f"{base}/{other.name}", timeout=60) as response:
            other.write_bytes(response.read())
        sh("docker", "compose", "--project-directory", str(ROOT), "-f", str(other), "up", "-d", "--no-deps", "mysql")
        compose("up", "-d", "--pull", "missing", "--no-recreate")
        origin = sh("docker", "inspect", "--format", '{{index .Config.Labels "com.docker.compose.project.config_files"}}', "featherpanel_mysql")
        expect(origin == str(other), "the database runs from another Compose file")
    compose("up", "-d", "--pull", "missing", "--no-recreate")
    wait(healthy, f"the official {version} runs", 700)
    # A full official installation brings socat along; without it the official updater only restarts forever.
    if not shutil.which("socat"):
        sh("apt-get", "update", "-qq")
        sh("apt-get", "install", "-y", "-qq", "socat")
    sh("bash", "/tmp/official-install.bash", "--refresh-docker-updater-only")
    wait(lambda: active(OFFICIAL_SERVICE), "the official updater runs", 30)
    sql("""SET FOREIGN_KEY_CHECKS = 0;
        INSERT INTO featherpanel_users (username, first_name, last_name, email, password, uuid, remember_token)
            VALUES ('check', 'Check', 'User', 'check@example.org', 'x', '11111111-2222-3333-4444-555555555555', 'token');
        UPDATE featherpanel_mail_templates SET subject = 'Eigener Betreff', body = 'Eigener Text' LIMIT 3;""")
    panel(f"$config->setSetting('app_support_url', '{MARKER}');")
    sh("docker", "exec", "featherpanel_backend", "sh", "-c", "echo keep > public/attachments/check.txt")


def refusals() -> None:
    before = state()
    output = install("--pruefen")
    expect("Alles passt" in output and state() == before, "the check alone changes nothing")
    files = {name: (ROOT / name).read_text() for name in ("docker-compose.yml", ".env")}

    def refused(message: str, text: str) -> None:
        current = state()
        output = install("--ja", success=False)
        after = state()
        if after != current:
            print(f"  before: {current}\n  after:  {after}", flush=True)
        expect(text in output and "Es wurde nichts geändert" in output and after == current, f"refused: {message}")

    own = OVERRIDE.read_text() if OVERRIDE.exists() else None
    if own:
        expect(all(name in output for name in OWN_HOSTS) and own_hosts(), "the check names the own hosts")
    OVERRIDE.write_text((own or "services:\n  backend:\n").replace("  backend:\n", "  backend:\n    labels:\n      eigenes: label\n"))
    refused("an override file with other settings", "backend: labels")
    if own:
        OVERRIDE.write_text(own)
    else:
        OVERRIDE.unlink()
    (ROOT / "compose.yaml").write_text("services: {}\n")
    refused("another main Compose file", "ersetzt die offizielle docker-compose.yml")
    (ROOT / "compose.yaml").unlink()
    (ROOT / "docker-compose.yml").write_text(files["docker-compose.yml"].replace(
        "TRUST_PROXY_HEADERS=true", "TRUST_PROXY_HEADERS=true\n      - EIGENE_VARIABLE=1").replace(
        "  redis:\n    image", "  eigener:\n    image: redis\n\n  redis:\n    image", 1))
    refused("a changed Compose file", "backend: EIGENE_VARIABLE")
    (ROOT / "docker-compose.yml").write_text(files["docker-compose.yml"])
    (ROOT / ".env").write_text(files[".env"].replace("check-panel", "falsch"))
    refused("a password that does not match", "passt nicht zum laufenden")
    (ROOT / ".env").write_text(files[".env"])
    sh("docker", "network", "create", "fremd")
    sh("docker", "network", "connect", "fremd", "featherpanel_frontendv2")
    refused("an additional network", "zusätzlichen Docker-Netzwerken")
    sh("docker", "network", "disconnect", "fremd", "featherpanel_frontendv2")
    sh("docker", "network", "rm", "fremd")
    sh("docker", "stop", "featherpanel_mcp")
    refused("a stopped container", "läuft nicht")
    sh("docker", "start", "featherpanel_mcp")
    wait(healthy, "the official panel is complete again")


def failed_moves(before: str) -> None:
    files = {path.name: path.read_bytes() for path in ROOT.iterdir() if path.is_file()}

    def unchanged() -> None:
        expect({path.name: path.read_bytes() for path in ROOT.iterdir() if path.is_file()} == files, "Compose files and settings are unchanged")
        if OVERRIDE.exists():
            expect(own_hosts(), "the own hosts are back")
        expect(sh("docker", "exec", "featherpanel_backend", "cat", "public/attachments/check.txt") == "keep", "files in the volumes are kept")

    print("An error after the switch", flush=True)
    failing = installer.Installer(tag(), True)
    failing.source = Path("/tmp/installer-check")
    failing.source.mkdir(exist_ok=True)
    for name in installer.FILES:
        (failing.source / name).write_bytes((SOURCE / name if name == "docker-compose.yml" else HERE / name).read_bytes())

    def fail(*_) -> None:
        # The new panel has already changed data when the error appears.
        sql("DELETE FROM featherpanel_users; UPDATE featherpanel_settings SET value = 'x'")
        raise RuntimeError("Absicht")

    failing.check_result = fail
    try:
        failing.adopt()
    except RuntimeError as error:
        expect(str(error) == "Absicht", "the move stops at the simulated error")
    else:
        raise AssertionError("The simulated error was ignored")
    expect(failing.records()[0]["result"] == "failed", "the failed move is recorded")
    official_runs("the official panel is back", before)
    unchanged()

    for step in ("backup", "switch"):
        print(f"The machine stops during the step {step}", flush=True)
        installer.start_unit(tag(), True, failing.source)
        while failing.records()[0].get("step") != step or failing.records()[0]["result"] != "running":
            time.sleep(0.2)
        time.sleep(1 if step == "backup" else 25)
        sh("systemctl", "kill", "--signal=KILL", installer.UNIT)
        sh("docker", "restart", "featherpanel_mysql")
        wait(lambda: not active(installer.UNIT), "the installer is gone", 30)
        expect(failing.unfinished(), "the move is unfinished")
        if step == "backup":
            sh("systemctl", "start", installer.UNIT)  # what systemd does after a reboot
            wait(lambda: not active(installer.UNIT) and not failing.unfinished(), "the service cleans up after a reboot", 700)
        else:
            output = install("--ja", success=False)
            expect("bisheriges Panel" in output, "the installer cleans up when it is started again")
        official_runs("the official panel is back", before)
        unchanged()


def move(before: str) -> None:
    own = own_hosts()
    output = install("--ja")
    expect("Fertig. Dein Panel läuft jetzt mit" in output and "Hinweis:" not in output, "the move succeeded without a warning")
    expect("FP-" in output, "the installation ID is shown")
    expect(healthy() and all(image(name) == f"ghcr.io/juli22292/featherpanel-{name.replace('_', '-')}:{tag()}"
                             for name in ("backend", "frontendv2", "mcp", "async_runner")), f"{tag()} runs")
    expect(data() == before, "no data was lost")
    expect(setting("app_support_url") == MARKER, "encrypted settings are readable")
    expect(sh("docker", "exec", "featherpanel_backend", "cat", "public/attachments/check.txt") == "keep", "files in the volumes are kept")
    expect(active(FORK_SERVICE) and not active(OFFICIAL_SERVICE) and sh("systemctl", "is-enabled", OFFICIAL_SERVICE, check=False) != "enabled",
           "the fork's updater replaced the official one")
    ports = sh("docker", "port", "featherpanel_frontendv2")
    expect(f"0.0.0.0:{PORT}" in ports, f"the panel is reachable as before ({ports})")
    expect(own_hosts() == own and not OVERRIDE.exists(), "own hosts are kept without the override file")
    expect("# Eigene Zeile" in (ROOT / ".env").read_text(), "own lines in the settings are kept")
    expect(sh("docker", "exec", "featherpanel_backend", "sh", "-c",
              "curl -s -o /dev/null -w '%{http_code}' -H \"X-Featherpanel-Update-Token: $DOCKER_UPDATER_TOKEN\" http://host.docker.internal:9418/history") == "200",
           "the panel reaches its updater")
    expect(not installer.UNIT_FILE.exists() and not installer.STAGE.exists(), "the installer left no service behind")
    after = state()
    expect("läuft diese Version schon" in install("--ja") and state() == after, "a second run changes nothing")
    # Later "docker compose up -d" by hand must not lose the database or the port.
    compose("up", "-d", "--pull", "never")
    wait(healthy, "docker compose up -d by hand works")
    expect(data() == before and own_hosts() == own, "no data and no own hosts were lost")


def round_trip(before: str) -> None:
    print("Emergency switch back to the official release and a second move", flush=True)
    own = own_hosts()
    print(sh("python3", "/etc/featherpanel/fork-updater/updater.py", "--config", "/etc/featherpanel/fork-updater/config.json", "--switch-to-official"), flush=True)
    wait(lambda: active(OFFICIAL_SERVICE) and not active(FORK_SERVICE), "the official updater runs", 60)
    time.sleep(8)
    official_runs("the official panel runs again", before)
    expect(own_hosts() == own, "own hosts are kept")
    expect(f"0.0.0.0:{PORT}" in sh("docker", "port", "featherpanel_frontendv2"), "the panel is reachable as before")
    move(before)


def new() -> None:
    before = sh("docker", "ps", "--all", "--quiet")
    expect("Neuinstallation ist möglich" in install("--pruefen") and not ROOT.exists() and sh("docker", "ps", "--all", "--quiet") == before,
           "the check alone changes nothing")
    if "--without-docker" in sys.argv:
        # Removing the packages keeps the loaded images under /var/lib/docker.
        packages = sh("sh", "-c", "dpkg-query -W -f '${Package}\\n' | grep -E '^(docker|containerd|moby-)'").split()
        sh("systemctl", "stop", "docker.socket", "docker", "containerd")
        sh("apt-get", "remove", "-y", *packages)
        expect("Docker ist nicht installiert" in install("--pruefen", success=False), "the check does not install Docker")
    output = install("--ja", "--port", PORT, "--nur-lokal")
    expect("Fertig" in output and "FP-" in output and healthy(), "the new panel runs")
    expect(sh("docker", "port", "featherpanel_frontendv2") == f"80/tcp -> 127.0.0.1:{PORT}", "it is only reachable on this machine")
    expect(active(FORK_SERVICE), "the updater runs")
    expect((ROOT / ".env").stat().st_mode & 0o077 == 0, "only root can read the passwords")
    expect("läuft diese Version schon" in install("--ja"), "a second run changes nothing")
    # An installation that stopped before its containers existed.
    sh("systemctl", "disable", "--now", FORK_SERVICE)
    compose("down")
    expect("angefangene Installation" in install("--ja") and healthy() and active(FORK_SERVICE), "an interrupted installation is finished")
    compose("down")
    (ROOT / "docker-compose.yml").unlink()
    expect("Daten eines früheren FeatherPanel" in install("--ja", success=False), "old data is never overwritten")


def main() -> None:
    if ROOT.exists() or sh("docker", "ps", "-aq", "--filter", "name=featherpanel_"):
        raise SystemExit("A panel is already installed here. This check only runs on a disposable machine.")
    if sys.argv[1] == "new":
        new()
    else:
        global OFFICIAL_TABLES
        local = "--local-images" in sys.argv
        install_official(sys.argv[2], local, "--own-settings" in sys.argv)
        OFFICIAL_TABLES = sql("SHOW TABLES").splitlines()
        before = data()
        refusals()
        if "--quick" not in sys.argv:
            failed_moves(before)
        move(before)
        if "--round-trip" in sys.argv:
            round_trip(before)
    print("All checks passed", flush=True)


if __name__ == "__main__":
    main()
