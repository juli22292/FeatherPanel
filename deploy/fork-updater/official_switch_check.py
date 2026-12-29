#!/usr/bin/env python3
"""End-to-end check of the move to the official FeatherPanel on a disposable machine.

    sudo python3 official_switch_check.py <fork tag>

It installs this fork's released images with Docker Compose and the host updater,
lets a move fail on purpose, moves the panel to the official release, updates it with
the official host updater and finally returns to the fork. It needs root, systemd and
Docker, and it refuses to run where a panel is already installed. The release
workflow runs it before a release is published.
"""

from __future__ import annotations

import importlib.util
import json
import re
import subprocess
import sys
import time
import urllib.error
import urllib.request
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path("/var/www/featherpanel")
CONFIG = "/etc/featherpanel/fork-updater/config.json"
UPDATER = "/etc/featherpanel/fork-updater/updater.py"
FORK_SERVICE, OFFICIAL_SERVICE = "featherpanel-fork-updater.service", "featherpanel-docker-updater.service"
MARKER = "kept across the move"
PORT = "80/tcp -> 127.0.0.1:4839"
# Loads the installed panel code in its container, so settings are read with its own encryption key.
PANEL = ("$_SERVER['DOCUMENT_ROOT'] = '/var/www/html'; chdir('/var/www/html'); require 'boot/constants.php';"
         "require 'storage/packages/autoload.php'; $app = new App\\App(false, false, true); $app->loadEnv(); $config = $app->getConfig();")


def sh(*command: str, check: bool = True, stdin: str | None = None) -> str:
    result = subprocess.run(command, text=True, input=stdin, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    if check and result.returncode:
        raise RuntimeError(f"{' '.join(command)[:200]}: {result.stderr.strip()[-1500:] or result.stdout[-1500:]}")
    return result.stdout.strip()


def expect(condition, message: str) -> None:
    if not condition:
        raise AssertionError(message)
    print(f"  ok: {message}", flush=True)


def wait(check, message: str, seconds: int = 400) -> None:
    end = time.monotonic() + seconds
    while time.monotonic() < end:
        try:
            if check():
                print(f"  ok: {message}", flush=True)
                return
        except (RuntimeError, OSError, ValueError):
            pass
        time.sleep(3)
    raise AssertionError(f"Timed out: {message}")


def sql(statement: str, database: str = "featherpanel") -> str:
    return sh("docker", "exec", "-i", "featherpanel_mysql", "sh", "-c",
              f'exec mariadb -N -B -u root -p"$MARIADB_ROOT_PASSWORD" {database}', stdin=statement)


def schema(database: str) -> list[str]:
    dump = sh("docker", "exec", "featherpanel_mysql", "sh", "-c",
              f'exec mariadb-dump -u root -p"$MARIADB_ROOT_PASSWORD" --no-data --skip-comments --compact {database}')
    return re.sub(r" AUTO_INCREMENT=\d+", "", dump).splitlines()


def data() -> str:
    """Accounts, settings and this fork's own rows. The hourly tasks write to other settings and tables."""
    return sql("""SELECT uuid, username, email FROM featherpanel_users ORDER BY id;
        SELECT name, value FROM featherpanel_settings WHERE name IN ('app_support_url', 'server_minecraft_curseforge_key') ORDER BY name;
        SELECT domain FROM featherpanel_managed_proxies;
        SELECT user_uuid, scope FROM featherpanel_chatbot_conversations;
        SELECT name, MD5(body) FROM featherpanel_mail_templates ORDER BY name;
        SELECT script FROM featherpanel_migrations ORDER BY script;""")


def image(service: str = "backend") -> str:
    return sh("docker", "inspect", "--format", "{{.Config.Image}}", f"featherpanel_{service}")


def healthy() -> bool:
    return all(sh("docker", "inspect", "--format", "{{.State.Health.Status}}", f"featherpanel_{name}") == "healthy"
               for name in ("backend", "frontendv2", "mcp"))


def panel(code: str) -> str:
    return sh("docker", "exec", "featherpanel_backend", "php", "-d", "display_errors=0", "-r", PANEL + code)


def setting(name: str) -> str:
    return panel(f"echo $config->getSetting('{name}', '(missing)');")


def active(service: str) -> bool:
    return sh("systemctl", "is-active", service, check=False) == "active"


def latest_record() -> dict:
    return json.loads((ROOT / "fork-update-backups/history.json").read_text())[0]


def updater_call(path: str, body: dict | None = None, timeout: int = 10) -> tuple[int, dict]:
    config = json.loads(Path(CONFIG).read_text())
    request = urllib.request.Request(f"http://{config['bind_host']}:9418{path}",
                                     data=None if body is None else json.dumps(body).encode(),
                                     headers={"X-Featherpanel-Update-Token": Path(config["token_file"]).read_text().strip(),
                                              "Content-Type": "application/json"})
    try:
        with urllib.request.urlopen(request, timeout=timeout) as response:
            return response.status, json.load(response)
    except urllib.error.HTTPError as error:
        return error.code, {}


def install_fork(tag: str) -> None:
    ROOT.mkdir(parents=True)
    (ROOT / "docker-compose.yml").write_bytes((HERE.parent.parent / "docker-compose.yml").read_bytes())
    environment = ROOT / "panel.env"
    environment.write_text(f"FEATHERPANEL_IMAGE_TAG={tag}\nFEATHERPANEL_BIND_ADDRESS=127.0.0.1\nFEATHERPANEL_PANEL_PORT=4839\n"
                           "MARIADB_ROOT_PASSWORD=check-root\nMARIADB_PASSWORD=check-panel\nREDIS_PASSWORD=check-redis\n"
                           "DOCKER_UPDATER_TOKEN=check-token-0123456789\n")
    environment.chmod(0o600)
    sh("docker", "compose", "-p", "featherpanel", "--env-file", str(environment), "-f", str(ROOT / "docker-compose.yml"), "up", "-d")
    wait(healthy, f"the fork {tag} runs")


def seed() -> None:
    sql("""SET FOREIGN_KEY_CHECKS = 0;
        INSERT INTO featherpanel_users (username, first_name, last_name, email, password, uuid, remember_token)
            VALUES ('check', 'Check', 'User', 'check@example.org', 'x', '11111111-2222-3333-4444-555555555555', 'token');
        INSERT INTO featherpanel_managed_proxies (server_id, allocation_id, domain, ip, port) VALUES (1, 1, 'check.example.org', '192.0.2.1', 80);
        INSERT INTO featherpanel_chatbot_conversations (user_uuid, scope, title) VALUES ('11111111-2222-3333-4444-555555555555', 'legacy', 'Check');
        INSERT INTO featherpanel_mail_queue (user_uuid, subject, body, status, template_name)
            VALUES ('11111111-2222-3333-4444-555555555555', 'Check', 'Check', 'sent', 'forgot_password');""")
    panel(f"$config->setSetting('app_support_url', '{MARKER}'); $config->setSetting('server_minecraft_curseforge_key', 'fork only');")
    expect(setting("app_support_url") == MARKER, "the test data is in place")


def interrupted_update(tag: str) -> None:
    """The state a server is in when its updater was killed while it backed up the panel."""
    before = data()
    record = {"id": "0" * 32, "action": "update", "from": tag, "to": "v999.0.0", "result": "running",
              "started_at": "2026-12-29T15:24:00+00:00", "finished_at": None, "migrations": []}
    (ROOT / "fork-update-backups").mkdir(mode=0o700, exist_ok=True)
    (ROOT / "fork-update-backups/history.json").write_text(json.dumps([record]))
    sh("docker", "stop", *(f"featherpanel_{name}" for name in ("async_runner", "mcp", "frontendv2", "backend", "redis")))
    print(sh("bash", str(HERE / "install.sh"), "--renew"), flush=True)
    wait(lambda: healthy() and latest_record()["finished_at"], "renewing the updater brings the stopped panel back")
    expect(latest_record()["result"] == "failed" and image().endswith(f":{tag}"), "the interrupted update is recorded as failed")
    expect(data() == before, "no data was lost")


def failed_move(tag: str) -> None:
    before = data()
    files = [(ROOT / name).read_bytes() for name in ("docker-compose.yml", "panel.env")]
    spec = importlib.util.spec_from_file_location("updater", UPDATER)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    updater = module.Updater(json.loads(Path(CONFIG).read_text()))
    genuine = updater.wait_until_official

    def fail(version: str) -> None:
        genuine(version)
        raise RuntimeError("failed on purpose")

    updater.wait_until_official = fail
    try:
        updater.switch_to_official()
    except RuntimeError as error:
        expect("failed on purpose" in str(error), f"the move stops at the simulated error ({error})")
    else:
        raise AssertionError("The simulated error was ignored")
    expect(latest_record()["result"] == "failed", "the failed move is recorded")
    expect(image() == f"ghcr.io/juli22292/featherpanel-backend:{tag}" and healthy(), "the fork runs again")
    expect(data() == before, "no data was lost")
    expect([(ROOT / name).read_bytes() for name in ("docker-compose.yml", "panel.env")] == files, "Compose file and settings are unchanged")
    expect(not (ROOT / ".env").exists(), "no official settings file is left behind")
    expect(active(FORK_SERVICE), "the fork's updater still runs")


def move() -> None:
    previous = latest_record()["id"]
    expect(updater_call("/official", {"confirm": "yes"})[0] == 400, "an unconfirmed move is refused")
    expect(updater_call("/official", {"confirm": "official"})[0] == 202, "the move starts through the updater service")
    wait(lambda: latest_record()["id"] != previous, "the move is recorded", 60)
    # Neither renewing nor stopping the updater may interrupt a running operation.
    renewal = subprocess.Popen(["bash", str(HERE / "install.sh"), "--renew"], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    time.sleep(3)
    sh("systemctl", "stop", "--no-block", FORK_SERVICE)
    wait(lambda: latest_record()["id"] != previous and latest_record()["finished_at"], "the move ends", 900)
    entry = latest_record()
    print(f"  {entry}", flush=True)
    output = renewal.communicate(timeout=60)[0]
    expect("An update is running" in output and renewal.returncode, f"the renewal waited and then left the moved panel alone ({output.strip()})")
    expect(entry["result"] == "success", "the move succeeded")
    expect(entry["warnings"] == [], "the official updater was set up without a warning")
    expect(all(image(name) == f"ghcr.io/mythicalltd/featherpanel-{name.replace('_', '-')}:latest"
               for name in ("backend", "frontendv2", "mcp", "async_runner")) and healthy(), f"the official {entry['to']} runs")


def compare_with_official() -> None:
    """The moved database must look like one that only ever ran the official migrations."""
    sql("CREATE DATABASE reference; GRANT ALL ON reference.* TO 'featherpanel'@'%'", "mysql")
    network = sh("docker", "inspect", "--format", "{{range $name, $_ := .NetworkSettings.Networks}}{{$name}}{{end}}", "featherpanel_backend")
    script = ("printf 'DATABASE_HOST=mysql\\nDATABASE_PORT=3306\\nDATABASE_DATABASE=reference\\nDATABASE_USER=featherpanel\\nDATABASE_PASSWORD=check-panel\\n"
              "DATABASE_ENCRYPTION=xchacha20\\nDATABASE_ENCRYPTION_KEY=\\nREDIS_HOST=redis\\nREDIS_PASSWORD=check-redis\\n' > storage/config/.env; php cli migrate")
    sh("docker", "run", "--rm", "--network", network, "-w", "/var/www/html", "--entrypoint", "sh", image(), "-c", script)
    moved, reference = schema("featherpanel"), schema("reference")
    difference = [line for line in moved if line not in reference] + [line for line in reference if line not in moved]
    expect(moved == reference, f"the tables match the official release {difference[:10]}")
    for query in ("SELECT name, MD5(subject), MD5(body) FROM featherpanel_mail_templates ORDER BY name",
                  "SELECT slug, MD5(body) FROM featherpanel_mail_components ORDER BY slug",
                  "SELECT script FROM featherpanel_migrations ORDER BY script"):
        expect(sql(query) == sql(query, "reference"), f"same result as the official release: {query}")
    sql("DROP DATABASE reference", "mysql")
    names = sql("SELECT name FROM featherpanel_settings").splitlines()
    left = [name for name in names if name.startswith(("panel_license", "panel_installation", "server_minecraft_", "server_reverse_proxy_"))]
    expect(not left, f"no settings of the fork are left {left}")
    expect(setting("app_support_url") == MARKER, "the panel's own settings are kept and readable")
    expect("check@example.org" in sql("SELECT email FROM featherpanel_users"), "the accounts are kept")


def official_host() -> None:
    wait(lambda: active(OFFICIAL_SERVICE) and not active(FORK_SERVICE), "the official updater replaced the fork's updater", 60)
    # The fork's updater was stopped above, so this can be true before the delayed hand-over restarts the official one.
    wait(lambda: not sh("systemctl", "list-units", "--all", "--plain", "--no-legend", "run-*.timer", "run-*.service"),
         "the hand-over is complete", 90)
    environment, compose = (ROOT / ".env").read_text(), (ROOT / "docker-compose.yml").read_text()
    expect("juli22292" not in environment + compose, "Compose file and settings no longer refer to the fork")
    expect(sh("docker", "port", "featherpanel_frontendv2") == PORT, "the panel is still published on 127.0.0.1 only")


def official_update() -> None:
    created = sh("docker", "inspect", "--format", "{{.Created}}", "featherpanel_backend")
    status, answer = updater_call("/update", {}, 900)
    expect(status == 200 and answer.get("success") is True, "the official updater accepts an update")
    wait(healthy, "the panel runs after an official update")
    expect(sh("docker", "inspect", "--format", "{{.Created}}", "featherpanel_backend") != created, "the official update replaced the containers")
    expect(sh("docker", "port", "featherpanel_frontendv2") == PORT, "the port is unchanged after an official update")
    expect(setting("app_support_url") == MARKER, "the settings survive an official update")


def back(tag: str, before: str) -> None:
    print(sh("python3", UPDATER, "--config", CONFIG, "--return-to-fork"), flush=True)
    expect(image() == f"ghcr.io/juli22292/featherpanel-backend:{tag}" and healthy(), "the fork runs again")
    expect(data() == before, "the data from before the move is back")
    wait(lambda: active(FORK_SERVICE) and not active(OFFICIAL_SERVICE), "the fork's updater runs again", 60)
    wait(lambda: updater_call("/history")[0] == 200, "the fork's updater answers", 30)


def main() -> None:
    tag = sys.argv[1]
    if ROOT.exists() or sh("docker", "ps", "-aq", "--filter", "name=featherpanel_"):
        raise SystemExit("A panel is already installed here. This check only runs on a disposable machine.")
    print("Install the fork", flush=True)
    install_fork(tag)
    seed()
    print(sh("bash", str(HERE / "install.sh"), str(ROOT / "docker-compose.yml"), str(ROOT / "panel.env")), flush=True)
    before = data()
    print("Interrupted update", flush=True)
    interrupted_update(tag)
    print("Failed move", flush=True)
    failed_move(tag)
    print("Move to the official release", flush=True)
    move()
    compare_with_official()
    official_host()
    if "--skip-official-update" not in sys.argv:
        print("Official update", flush=True)
        official_update()
    print("Return to the fork", flush=True)
    back(tag, before)
    print("All checks passed", flush=True)


if __name__ == "__main__":
    main()
