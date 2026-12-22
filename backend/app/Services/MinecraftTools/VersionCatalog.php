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

use App\Cache\Cache;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use App\Services\MinecraftTools\Content\ContentSource;
use App\Services\MinecraftTools\Providers\ProviderException;

/** Server software for Minecraft Java with its Minecraft versions and builds, from the official sites. */
final class VersionCatalog
{
    /** Software => kind. "script" needs the install container, "jar" is a plain download. */
    public const SOFTWARE = [
        'paper' => 'jar',
        'purpur' => 'jar',
        'folia' => 'jar',
        'spigot' => 'script',
        'vanilla' => 'jar',
        'fabric' => 'jar',
        'quilt' => 'script',
        'neoforge' => 'script',
        'forge' => 'script',
        'velocity' => 'jar',
    ];

    private const MAX_BUILDS = 60;
    private const PAPER = 'https://fill.papermc.io/v3/projects/';
    private const PURPUR = 'https://api.purpurmc.org/v2/purpur';
    private const MOJANG = 'https://piston-meta.mojang.com/mc/game/version_manifest_v2.json';
    private const FABRIC = 'https://meta.fabricmc.net/v2/versions/';
    private const QUILT = 'https://meta.quiltmc.org/v3/versions/';
    private const FORGE = 'https://files.minecraftforge.net/net/minecraftforge/forge/';
    private const FORGE_MAVEN = 'https://maven.minecraftforge.net/net/minecraftforge/forge/';
    private const NEOFORGE_API = 'https://maven.neoforged.net/api/maven/versions/releases/net/neoforged/';
    private const NEOFORGE_MAVEN = 'https://maven.neoforged.net/releases/net/neoforged/';
    private const SPIGOT = 'https://hub.spigotmc.org/versions/';

    private Client $http;

    public function __construct()
    {
        $this->http = new Client([
            'timeout' => 20,
            'connect_timeout' => 10,
            'headers' => ['User-Agent' => ContentSource::userAgent()],
        ]);
    }

    /** @return string[] Minecraft versions (for Velocity its own), newest first */
    public function versions(string $software): array
    {
        $versions = match ($software) {
            'paper', 'folia', 'velocity' => array_merge(...array_values($this->json(self::PAPER . $software)['versions'] ?? [[]])),
            'purpur' => $this->json(self::PURPUR)['versions'] ?? [],
            'vanilla' => array_column(array_filter($this->json(self::MOJANG)['versions'] ?? [], static fn (array $v): bool => $v['type'] === 'release'), 'id'),
            'fabric' => self::stable($this->json(self::FABRIC . 'game')),
            'quilt' => self::stable($this->json(self::QUILT . 'game')),
            'forge' => array_map(static fn (int | string $version): string => (string) $version, array_keys($this->json(self::FORGE . 'maven-metadata.json'))),
            'neoforge' => array_values(array_unique(array_filter(array_map(self::neoForgeMinecraft(...), $this->neoForgeVersions())))),
            'spigot' => $this->spigotVersions(),
            default => throw new ProviderException('Unknown server software'),
        };
        if ($software === 'vanilla') {
            // Mojang offers no server for versions before 1.2.5.
            $versions = array_filter($versions, static fn (string $version): bool => version_compare($version, '1.2.5', '>='));
        }
        $versions = array_values(array_filter($versions, static fn (mixed $version): bool => is_string($version) && preg_match('/^[0-9A-Za-z._-]{1,50}$/', $version) === 1));
        usort($versions, static fn (string $a, string $b): int => version_compare(str_replace('_', '.', $b), str_replace('_', '.', $a)));

        return $versions;
    }

    /** @return list<array{id: string, name: string, channel: string, date: ?string, changes: string[]}> newest first */
    public function builds(string $software, string $version): array
    {
        $this->assertVersion($software, $version);
        $build = static fn (string $id, string $channel = 'release', ?string $date = null, array $changes = [], ?string $name = null): array => [
            'id' => $id,
            'name' => $name ?? $id,
            'channel' => $channel,
            'date' => $date,
            'changes' => array_values(array_filter(array_map(static fn (mixed $text): string => trim(strtok((string) $text, "\n") ?: ''), $changes))),
        ];

        $builds = match ($software) {
            'paper', 'folia', 'velocity' => array_map(static fn (array $b): array => $build(
                (string) $b['id'],
                match (strtoupper((string) ($b['channel'] ?? ''))) {
                    'STABLE', 'RECOMMENDED', 'DEFAULT' => 'release',
                    'BETA' => 'beta',
                    default => 'alpha',
                },
                $b['time'] ?? null,
                array_column($b['commits'] ?? [], 'message'),
                '#' . $b['id'],
            ), $this->paperBuilds($software, $version)),
            'purpur' => array_reverse(array_map(static fn (array $b): array => $build(
                (string) $b['build'],
                'release',
                isset($b['timestamp']) ? gmdate('c', intdiv((int) $b['timestamp'], 1000)) : null,
                array_column($b['commits'] ?? [], 'description'),
                '#' . $b['build'],
            ), array_values(array_filter(
                $this->json(self::PURPUR . '/' . $version . '?detailed=true')['builds']['all'] ?? [],
                static fn (mixed $b): bool => is_array($b) && ($b['result'] ?? '') === 'SUCCESS',
            )))),
            'vanilla' => [$build($version, 'release', array_column($this->json(self::MOJANG)['versions'], 'releaseTime', 'id')[$version] ?? null)],
            'spigot' => [$build('latest', name: 'BuildTools')],
            'fabric', 'quilt' => array_map(
                static fn (array $entry): array => $build(
                    (string) $entry['loader']['version'],
                    ($entry['loader']['stable'] ?? !str_contains((string) $entry['loader']['version'], '-')) ? 'release' : 'beta',
                    name: 'Loader ' . $entry['loader']['version'],
                ),
                $this->json(($software === 'fabric' ? self::FABRIC : self::QUILT) . 'loader/' . $version),
            ),
            'forge' => $this->forgeBuilds($version, $build),
            'neoforge' => array_map(
                static fn (string $id): array => $build($id, str_contains($id, 'beta') || str_contains($id, 'alpha') ? 'beta' : 'release'),
                array_reverse(array_values(array_filter($this->neoForgeVersions(), static fn (string $id): bool => self::neoForgeMinecraft($id) === $version))),
            ),
            default => [],
        };

        return array_slice($builds, 0, self::MAX_BUILDS);
    }

    /**
     * What to download for one build.
     *
     * @return array{type: string, minecraft: string, version: string, url?: string, algo?: string, sum?: string}
     */
    public function loader(string $software, string $version, string $build): array
    {
        if (preg_match('/^[A-Za-z0-9._+-]{1,100}$/', $build) !== 1) {
            throw new ProviderException('Unknown build');
        }
        $result = ['type' => $software, 'minecraft' => $software === 'velocity' ? '' : $version, 'version' => $build];
        switch ($software) {
            case 'paper':
            case 'folia':
            case 'velocity':
                foreach ($this->paperBuilds($software, $version) as $entry) {
                    if ((string) $entry['id'] === $build) {
                        $download = $entry['downloads']['server:default'] ?? throw new ProviderException('This build has no download');

                        return [...$result, 'type' => 'jar', 'url' => (string) $download['url'], 'algo' => 'sha256', 'sum' => (string) ($download['checksums']['sha256'] ?? '')];
                    }
                }
                throw new ProviderException('Unknown build');
            case 'purpur':
                $this->assertVersion($software, $version);

                return [...$result, 'type' => 'jar', 'url' => self::PURPUR . '/' . $version . '/' . $build . '/download'];
            case 'vanilla':
                $manifest = array_column($this->json(self::MOJANG)['versions'], 'url', 'id')[$version] ?? throw new ProviderException('Unknown version');
                $server = $this->json($manifest, 1440)['downloads']['server'] ?? throw new ProviderException('This version has no server');

                return [...$result, 'type' => 'jar', 'url' => (string) $server['url'], 'algo' => 'sha1', 'sum' => (string) $server['sha1']];
            case 'fabric':
                $installer = self::stable($this->json(self::FABRIC . 'installer'))[0] ?? throw new ProviderException('Fabric offers no installer');

                return [...$result, 'url' => self::FABRIC . 'loader/' . rawurlencode($version) . '/' . $build . '/' . $installer . '/server/jar'];
            case 'quilt':
                return [...$result, 'url' => (string) ($this->json(self::QUILT . 'installer')[0]['url'] ?? throw new ProviderException('Quilt offers no installer'))];
            case 'forge':
                $full = $this->forgeVersion($version, $build);

                return [...$result, 'url' => self::FORGE_MAVEN . $full . '/forge-' . $full . '-installer.jar'];
            case 'neoforge':
                // NeoForge for 1.20.1 is still published as "forge".
                [$artifact, $full] = str_starts_with($build, '47.') || str_starts_with($build, '1.20.1-')
                    ? ['forge', '1.20.1-' . preg_replace('/^1\.20\.1-/', '', $build)]
                    : ['neoforge', $build];

                return [...$result, 'url' => self::NEOFORGE_MAVEN . $artifact . '/' . $full . '/' . $artifact . '-' . $full . '-installer.jar'];
            case 'spigot':
                $this->assertVersion($software, $version);

                return $result;
            default:
                throw new ProviderException('Unknown server software');
        }
    }

    /** Minecraft version of a NeoForge version: 21.4.10 is for 1.21.4, 26.4.1.5 for 26.4.1. */
    public static function neoForgeMinecraft(string $version): ?string
    {
        if (str_starts_with($version, '1.20.1-')) {
            return '1.20.1';
        }
        if (preg_match('/^(\d+)\.(\d+)\.(\d+)/', $version, $part) !== 1 || (int) $part[1] < 20) {
            return null;
        }
        if ((int) $part[1] >= 26) {
            return $part[1] . '.' . $part[2] . ($part[3] === '0' ? '' : '.' . $part[3]);
        }

        return '1.' . $part[1] . ($part[2] === '0' ? '' : '.' . $part[2]);
    }

    /** @return string[] oldest first */
    private function neoForgeVersions(): array
    {
        $legacy = array_filter(
            $this->json(self::NEOFORGE_API . 'forge')['versions'] ?? [],
            static fn (string $version): bool => str_starts_with($version, '1.20.1-47.'),
        );

        return array_values([...$legacy, ...($this->json(self::NEOFORGE_API . 'neoforge')['versions'] ?? [])]);
    }

    private function paperBuilds(string $software, string $version): array
    {
        $this->assertVersion($software, $version);

        return $this->json(self::PAPER . $software . '/versions/' . $version . '/builds', 10);
    }

    private function forgeBuilds(string $version, callable $build): array
    {
        $promos = $this->json(self::FORGE . 'promotions_slim.json')['promos'] ?? [];
        $recommended = $promos[$version . '-recommended'] ?? null;

        return array_map(static function (string $full) use ($version, $recommended, $build): array {
            // "1.20.1-47.2.0", old ones also repeat the version at the end.
            $short = (string) preg_replace('/^' . preg_quote($version, '/') . '-/', '', $full);
            $plain = (string) preg_replace('/-.*$/', '', $short);

            return $build($short, $recommended === null || $plain === $recommended ? 'release' : 'beta', name: $plain . ($plain === $recommended ? ' ★' : ''));
        }, array_reverse($this->json(self::FORGE . 'maven-metadata.json')[$version] ?? []));
    }

    /** Full Forge version. Modpacks only name the short one, but some old downloads repeat the Minecraft version. */
    private function forgeVersion(string $minecraft, string $build): string
    {
        $wanted = $minecraft . '-' . $build;
        foreach ($this->json(self::FORGE . 'maven-metadata.json')[$minecraft] ?? [] as $full) {
            if ($full === $wanted || str_starts_with($full, $wanted . '-')) {
                return $full;
            }
        }
        throw new ProviderException('Forge does not offer this version');
    }

    private function spigotVersions(): array
    {
        $cached = Cache::get('mctools:spigot');
        if (is_array($cached)) {
            return $cached;
        }
        try {
            preg_match_all('/href="(\d+\.\d+(?:\.\d+)?)\.json"/', (string) $this->http->get(self::SPIGOT)->getBody(), $matches);
        } catch (GuzzleException $e) {
            throw new ProviderException('SpigotMC did not answer', 0, $e);
        }
        Cache::put('mctools:spigot', $matches[1], 360);

        return $matches[1];
    }

    private function assertVersion(string $software, string $version): void
    {
        if (!in_array($version, $this->versions($software), true)) {
            throw new ProviderException('Unknown version');
        }
    }

    private function json(string $url, int $minutes = 60): array
    {
        $key = 'mctools:versions:' . hash('sha256', $url);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $data = json_decode((string) $this->http->get($url)->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (GuzzleException | \JsonException $e) {
            throw new ProviderException('The download site did not answer', 0, $e);
        }
        if (!is_array($data)) {
            throw new ProviderException('The download site sent an unexpected answer');
        }
        Cache::put($key, $data, $minutes);

        return $data;
    }

    /** @return string[] versions marked as stable, or all when none is */
    private static function stable(array $entries): array
    {
        $stable = array_filter($entries, static fn (array $entry): bool => ($entry['stable'] ?? false) === true);

        return array_column($stable ?: $entries, 'version');
    }
}
