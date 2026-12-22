<?php

/*
 * This file is part of FeatherPanel.
 *
 * Copyright (C) 2025 MythicalSystems Studios
 * Copyright (C) 2025 FeatherPanel Contributors
 * Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * See the LICENSE file or <https://www.gnu.org/licenses/>.
 */

namespace App\Services\MinecraftTools;

/**
 * Bash script that installs server software or a modpack in the install container of a server.
 *
 * Everything is prepared in a temporary folder first: when a download fails, the files of the
 * server are still untouched. The result is left in resultFile(), because the daemon reports an
 * installation as done whatever the script answers.
 */
final class InstallScript
{
    public const PREVIOUS_JAR = 'server-previous.jar';

    /** Lets Forge and NeoForge start through a plain "java -jar", see github.com/neoforged/ServerStarterJar. */
    private const STARTER_JAR = 'https://github.com/neoforged/ServerStarterJar/releases/latest/download/server.jar';
    private const BUILD_TOOLS = 'https://hub.spigotmc.org/jenkins/job/BuildTools/lastSuccessfulBuild/artifact/target/BuildTools.jar';
    private const DOWNLOADS_AT_ONCE = 6;

    public static function image(string $minecraft): string
    {
        return 'eclipse-temurin:' . MinecraftTools::javaFor($minecraft) . '-jdk';
    }

    public static function resultFile(int $id): string
    {
        return '/.fp-install-' . $id;
    }

    /**
     * @param array{
     *     id: int, jar: string, clean?: 'nothing'|'mods'|'all', remove?: string[],
     *     pack?: array{url: string, algo?: string, sum?: string, kind: 'overrides'|'server', folders?: string[]}|null,
     *     downloads?: list<array{url: string, path: string, algo?: string, sum?: string}>,
     *     loader: array{type: string, minecraft: string, version: string, url?: string}
     * } $plan
     */
    public static function build(array $plan): string
    {
        $steps = [self::prologue($plan)];
        if (!empty($plan['pack'])) {
            $steps[] = self::pack($plan['pack']);
        }
        if (!empty($plan['downloads'])) {
            $steps[] = self::downloads($plan['downloads']);
        }
        $steps[] = self::loader($plan['loader']);
        $steps[] = self::swap($plan['clean'] ?? 'nothing', $plan['remove'] ?? []);

        return implode("\n", $steps);
    }

    /** Relative path inside the server, or null when it could leave it or break the script. */
    public static function safePath(mixed $path): ?string
    {
        if (!is_string($path)) {
            return null;
        }
        $path = (string) preg_replace(['#/{2,}#', '#^(\./)+#'], ['/', ''], str_replace('\\', '/', $path));
        if ($path === '' || strlen($path) > 500 || $path[0] === '/' || $path[0] === '-' || str_ends_with($path, '/')
            || preg_match('/[|\x00-\x1f\x7f]/', $path) === 1 || array_intersect(['', '.', '..'], explode('/', $path)) !== []) {
            return null;
        }

        return $path;
    }

    /** Address for curl, or null when it is not https. */
    public static function safeUrl(mixed $url): ?string
    {
        if (!is_string($url)) {
            return null;
        }
        $url = str_replace(' ', '%20', $url);

        return preg_match('#^https://[^\s|"\'<>\\\\`\x00-\x1f]{4,2000}$#', $url) === 1 ? $url : null;
    }

    private static function prologue(array $plan): string
    {
        return "#!/bin/bash\n"
            . "# Written by the built-in Minecraft tools of FeatherPanel.\n"
            . 'RESULT=' . self::quote('/mnt/server' . self::resultFile((int) $plan['id'])) . "\n"
            . 'JAR=' . self::quote($plan['jar']) . "\n"
            . 'PREVIOUS=' . self::quote(self::PREVIOUS_JAR) . "\n"
            . 'export UA=' . self::quote(Content\ContentSource::userAgent()) . "\n"
            . <<<'BASH'
                set -u -o pipefail
                export HOME=/tmp
                cd /mnt/server || exit 1
                TMP=/mnt/server/.fp-install-tmp
                export FILES="$TMP/files"
                say() { echo "[FeatherPanel] $1"; }
                fail() {
                    say "ERROR: $1"
                    printf 'error:%s' "$1" > "$RESULT"
                    rm -rf "$TMP"
                    exit 1
                }
                fetch() { # address, target file, hash type, hash
                    local try
                    for try in 1 2 3; do
                        if curl -fsSL --proto '=https' --proto-redir '=https' --connect-timeout 20 --max-time 1800 -A "$UA" -o "$2.part" "$1"; then
                            if [ -z "${4:-}" ] || echo "$4  $2.part" | "${3}sum" -c --status -; then
                                mv "$2.part" "$2" && return 0
                            fi
                            echo "Checksum does not match: $1"
                        fi
                        sleep $((try * 2))
                    done
                    rm -f "$2.part"
                    return 1
                }
                export -f fetch
                need() {
                    local tool missing=()
                    for tool in "$@"; do command -v "$tool" > /dev/null || missing+=("$tool"); done
                    [ ${#missing[@]} -eq 0 ] && return
                    say "Installing ${missing[*]}"
                    { apt-get update -qq && apt-get install -y -qq "${missing[@]}"; } > /dev/null 2>&1 || fail "Could not install ${missing[*]}"
                }
                rm -rf "$TMP" /mnt/server/.fp-install-[0-9]*
                mkdir -p "$FILES" || fail 'Could not create the temporary folder'
                need curl

                BASH;
    }

    private static function pack(array $pack): string
    {
        $copy = $pack['kind'] === 'server'
            ? <<<'BASH'
                ROOT="$TMP/pack"
                # Many server packs hold everything in one more folder.
                while [ "$(find "$ROOT" -mindepth 1 -maxdepth 1 | wc -l)" = 1 ] && [ ! -d "$ROOT/mods" ]; do
                    INNER="$(find "$ROOT" -mindepth 1 -maxdepth 1 -type d)"
                    [ -n "$INNER" ] || break
                    ROOT="$INNER"
                done
                cp -a "$ROOT/." "$FILES/" || fail 'Could not copy the server pack'
                BASH
            : implode("\n", array_map(
                static fn (string $folder): string => 'if [ -d "$TMP/pack/"' . self::quote($folder) . ' ]; then cp -a "$TMP/pack/"' . self::quote($folder)
                    . '/. "$FILES/" || fail \'Could not copy the files of the modpack\'; fi',
                $pack['folders'] ?? ['overrides'],
            ));

        return "say 'Downloading the modpack'\nneed unzip\n"
            . 'fetch ' . self::quote($pack['url']) . ' "$TMP/pack.zip" ' . self::quote($pack['algo'] ?? '') . ' ' . self::quote($pack['sum'] ?? '')
            . " || fail 'Could not download the modpack'\n"
            . 'mkdir -p "$TMP/pack"; unzip -qo "$TMP/pack.zip" -d "$TMP/pack"' . "\n# Exit code 1 is only a warning.\n"
            . '[ $? -le 1 ] || fail \'Could not unpack the modpack\'' . "\n"
            . "find \"\$TMP/pack\" -type l -delete\n"
            . $copy . "\nrm -rf \"\$TMP/pack\" \"\$TMP/pack.zip\"\n";
    }

    private static function downloads(array $downloads): string
    {
        $lines = [];
        foreach ($downloads as $file) {
            $url = self::safeUrl($file['url'] ?? null);
            $path = self::safePath($file['path'] ?? null);
            $sum = (string) ($file['sum'] ?? '');
            $algo = (string) ($file['algo'] ?? '');
            if ($url === null || $path === null || preg_match('/^[a-f0-9]*$/i', $sum) !== 1 || !in_array($algo, ['', 'sha1', 'sha256', 'sha512'], true)) {
                throw new \RuntimeException('The modpack lists a file that cannot be installed safely');
            }
            $lines[] = $url . '|' . $path . '|' . $algo . '|' . strtolower($sum);
        }

        return "say 'Downloading " . count($lines) . " files'\n"
            . "cat > \"\$TMP/list\" <<'FP_FILE_LIST'\n" . implode("\n", $lines) . "\nFP_FILE_LIST\n"
            . <<<'BASH'
                get() {
                    IFS='|' read -r url path algo sum <<< "$1"
                    # Files that ship with the pack win over downloads.
                    [ -e "$FILES/$path" ] && return 0
                    mkdir -p "$(dirname "$FILES/$path")"
                    fetch "$url" "$FILES/$path" "$algo" "$sum" && echo "  $path" || { echo "  FAILED: $path"; return 1; }
                }
                export -f get
                BASH
            . "\nxargs -d '\\n' -P " . self::DOWNLOADS_AT_ONCE . " -I '{}' bash -c 'get \"\$1\"' _ '{}' < \"\$TMP/list\" || fail 'Some files could not be downloaded, see the install log'\n";
    }

    private static function loader(array $loader): string
    {
        $version = $loader['version'];
        $minecraft = $loader['minecraft'];
        $installer = isset($loader['url']) ? self::quote($loader['url']) : "''";

        $steps = match ($loader['type']) {
            'jar', 'fabric' => 'fetch ' . $installer . ' "$FILES/$JAR" || fail \'Could not download the server software\'',
            'quilt' => 'fetch ' . $installer . ' "$TMP/installer.jar" || fail \'Could not download the Quilt installer\'' . "\n"
                . '(cd "$FILES" && java -jar "$TMP/installer.jar" install server ' . self::quote($minecraft) . ' ' . self::quote($version) . ' --install-dir=. --download-server)'
                . " || fail 'The Quilt installer failed'\n"
                . 'mv "$FILES/server.jar" "$FILES/minecraft-server.jar" && mv "$FILES/quilt-server-launch.jar" "$FILES/$JAR" || fail \'The Quilt installer left no server\'' . "\n"
                . 'echo serverJar=minecraft-server.jar > "$FILES/quilt-server-launcher.properties"',
            'forge', 'neoforge' => 'fetch ' . $installer . ' "$TMP/installer.jar" || fail \'Could not download the installer\'' . "\n"
                . 'STARTER=' . self::quote(self::STARTER_JAR) . "\n"
                . <<<'BASH'
                    (cd "$FILES" && java -jar "$TMP/installer.jar" --installServer) || fail 'The installer failed, see the install log'
                    rm -f "$FILES/run.bat" "$FILES/installer.jar.log"
                    if [ -f "$FILES/run.sh" ]; then
                        fetch "$STARTER" "$FILES/$JAR" || fail 'Could not download the starter jar'
                        # Startup commands made for Forge look for this file.
                        ARGS="$(find "$FILES/libraries/net" -name unix_args.txt | head -n 1)"
                        [ -n "$ARGS" ] && cp "$ARGS" "$FILES/unix_args.txt"
                    else
                        # Before Minecraft 1.17 the installer leaves a jar that can be started directly.
                        FORGE="$(find "$FILES" -maxdepth 1 -name '*forge-*.jar' ! -name '*installer*' | head -n 1)"
                        [ -n "$FORGE" ] || fail 'The installer left no server'
                        [ "$FORGE" = "$FILES/$JAR" ] || mv "$FORGE" "$FILES/$JAR"
                    fi
                    BASH,
            'spigot' => "need git\n" . 'fetch ' . self::quote(self::BUILD_TOOLS) . ' "$TMP/BuildTools.jar" || fail \'Could not download BuildTools\'' . "\n"
                . 'mkdir -p "$TMP/build" "$TMP/out" && (cd "$TMP/build" && java -jar ../BuildTools.jar --rev ' . self::quote($minecraft) . ' --compile SPIGOT --output-dir ../out) || fail \'BuildTools could not build Spigot, see the install log\'' . "\n"
                . 'BUILT="$(find "$TMP/out" -maxdepth 1 -name \'spigot-*.jar\' | head -n 1)"' . "\n"
                . '[ -n "$BUILT" ] || fail \'BuildTools left no server\'' . "\n"
                . 'mv "$BUILT" "$FILES/$JAR"',
            default => throw new \RuntimeException('Unknown server software'),
        };

        return "say 'Preparing " . preg_replace('/[^A-Za-z0-9 ._+-]/', '', ucfirst($loader['type'] === 'jar' ? 'the server' : $loader['type']) . ' ' . $version) . "'\n" . $steps . "\n";
    }

    private static function swap(string $clean, array $remove): string
    {
        $old = match ($clean) {
            'all' => "say 'Deleting the old files'\n" . 'find . -mindepth 1 -maxdepth 1 ! -name \'.fp-install*\' -exec rm -rf {} + || fail \'Could not delete the old files\'',
            'mods' => 'rm -rf mods',
            default => ':',
        };
        foreach (array_filter(array_map(self::safePath(...), $remove)) as $path) {
            $old .= "\nrm -f -- " . self::quote($path);
        }

        return $old . "\n" . <<<'BASH'
            # Left over from another loader these would start the wrong server.
            rm -f run.sh unix_args.txt quilt-server-launcher.properties fabric-server-launcher.properties
            if [ -f "$JAR" ]; then mv -f "$JAR" "$PREVIOUS"; fi
            say 'Moving the new files into place'
            cp -af "$FILES/." /mnt/server/ || fail 'Could not write the new files'
            rm -rf "$TMP"
            printf ok > "$RESULT"
            say 'Done'
            exit 0

            BASH;
    }

    private static function quote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", str_replace("\0", '', $value)) . "'";
    }
}
