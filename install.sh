#!/usr/bin/env bash
# Installer for the juli22292 FeatherPanel fork (AGPL-3.0-or-later).
#
#   curl -fsSL https://raw.githubusercontent.com/juli22292/FeatherPanel/main/install.sh | sudo bash
#   ... | sudo bash -s -- --pruefen      only look, change nothing
#
# It installs the panel, or moves an existing official FeatherPanel to this version.
# This file only prepares the machine; deploy/fork-updater/installer.py does the work.
set -euo pipefail

repository='juli22292/FeatherPanel'
panel_root='/var/www/featherpanel'

stop() {
    printf '\n%s\n\nEs wurde nichts geändert.\n' "$1" >&2
    exit 1
}

confirm() {
    local answer
    for answer in "${arguments[@]}"; do
        [ "$answer" = '--ja' ] && return 0
    done
    printf '%s [J/n] ' "$1" >/dev/tty 2>/dev/null || stop 'Der Installer braucht ein Terminal für Rückfragen.'
    read -r answer </dev/tty || return 1
    [[ -z "$answer" || "$answer" =~ ^([jJ]|[jJ][aA]|[yY]|[yY][eE][sS])$ ]]
}

install_packages() {
    command -v apt-get >/dev/null || stop "Es fehlen Programme: $*. Installiere sie und starte den Installer noch einmal."
    confirm "Es fehlen Programme ($*). Jetzt installieren?" || stop "Ohne diese Programme geht es nicht: $*"
    apt-get update -qq
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "$@" >/dev/null
}

prepare_docker() {
    if ! command -v docker >/dev/null; then
        if [ -d "$panel_root" ] && [ -n "$(ls -A "$panel_root")" ]; then
            stop "Unter $panel_root liegt schon ein FeatherPanel ohne Docker. Das kann der Installer nicht umstellen."
        fi
        case " ${arguments[*]} " in *' --pruefen '*) stop 'Docker ist nicht installiert. Bei einer Neuinstallation richtet der Installer es ein.' ;; esac
        confirm 'Docker fehlt. Jetzt mit dem offiziellen Docker-Skript installieren?' || stop 'Ohne Docker geht es nicht.'
        curl -fsSL https://get.docker.com -o "$work/get-docker.sh"
        sh "$work/get-docker.sh"
        systemctl enable --now docker
    fi
    docker info >/dev/null 2>&1 || stop 'Docker läuft nicht. Starte es mit: systemctl start docker'
    docker compose version >/dev/null 2>&1 || stop 'Es fehlt "docker compose" (Version 2). Installiere das Paket docker-compose-plugin.'
}

main() {
    arguments=("$@")
    [ "$(uname -s)" = 'Linux' ] || stop 'Der Installer läuft nur auf Linux.'
    [ "$(id -u)" -eq 0 ] || stop 'Bitte mit sudo oder als root starten.'
    [ -d /run/systemd/system ] || stop 'Der Installer braucht ein System mit systemd.'

    work="$(mktemp -d)"
    trap 'rm -rf "$work"' EXIT

    local missing=() tool
    for tool in curl python3 openssl; do
        command -v "$tool" >/dev/null || missing+=("$tool")
    done
    command -v pgrep >/dev/null || missing+=(procps)
    command -v flock >/dev/null || missing+=(util-linux)
    [ "${#missing[@]}" -eq 0 ] || install_packages "${missing[@]}"
    python3 -c 'import sys; sys.exit(sys.version_info < (3, 9))' || stop 'Python 3.9 oder neuer wird gebraucht (Debian 11, Ubuntu 22.04 oder neuer).'
    prepare_docker

    local tag file options=()
    if [ -n "${FEATHERPANEL_INSTALLER_SOURCE:-}" ]; then
        # For tests: a checkout of this repository whose images are already loaded.
        tag="$(sed -n "s/^define('APP_VERSION', '\(v[0-9.]*\)');.*/\1/p" "$FEATHERPANEL_INSTALLER_SOURCE/backend/boot/constants.php")"
        cp "$FEATHERPANEL_INSTALLER_SOURCE"/deploy/fork-updater/{installer.py,updater.py,install.sh} \
            "$FEATHERPANEL_INSTALLER_SOURCE/docker-compose.yml" "$work/"
        options=(--skip-pull)
    else
        # GitHub redirects "latest" to the newest stable release.
        tag="$(curl -fsSL --retry 3 -o /dev/null -w '%{url_effective}' "https://github.com/$repository/releases/latest")" \
            || stop 'GitHub ist nicht erreichbar. Prüfe die Internetverbindung des Servers.'
        tag="${tag##*/}"
        [[ "$tag" =~ ^v[0-9]+\.[0-9]+\.[0-9]+(\.[0-9]+)?$ ]] || stop 'Es wurde keine veröffentlichte Version gefunden.'
        for file in deploy/fork-updater/installer.py deploy/fork-updater/updater.py deploy/fork-updater/install.sh docker-compose.yml; do
            curl -fsSL --retry 3 -o "$work/${file##*/}" "https://raw.githubusercontent.com/$repository/$tag/$file" \
                || stop "Die Datei $file von $tag konnte nicht geladen werden. Versuche es später noch einmal."
        done
    fi

    PYTHONDONTWRITEBYTECODE=1 python3 "$work/installer.py" --tag "$tag" "${options[@]}" "$@"
}

# The whole file has to arrive before anything runs, so that a broken download does nothing.
main "$@"
