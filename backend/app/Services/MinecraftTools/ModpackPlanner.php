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

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use App\Services\MinecraftTools\Content\FtbContent;
use App\Services\MinecraftTools\Content\ContentSource;
use App\Services\MinecraftTools\Content\ModrinthContent;
use App\Services\MinecraftTools\Content\CurseForgeContent;
use App\Services\MinecraftTools\Providers\ProviderException;

/**
 * Turns a version of a modpack into the downloads and the server software it needs.
 *
 * A plan: name, version_name, minecraft, loader {type, minecraft, version, ...}, pack (archive or null),
 * downloads, files (paths of the downloads) and skipped (files to add by hand: name and url).
 */
final class ModpackPlanner
{
    private const MAX_PACK_BYTES = 1073741824;
    private const MAX_FILES = 3000;

    /** The only hosts the .mrpack format allows. */
    private const MODRINTH_HOSTS = ['cdn.modrinth.com', 'github.com', 'raw.githubusercontent.com', 'gitlab.com'];
    private const MODRINTH_LOADERS = ['fabric-loader' => 'fabric', 'quilt-loader' => 'quilt', 'forge' => 'forge', 'neoforge' => 'neoforge'];

    public function __construct(private readonly VersionCatalog $catalog = new VersionCatalog())
    {
    }

    public function plan(string $source, string $projectId, string $versionId): array
    {
        $plan = match ($source) {
            'modrinth' => $this->modrinth($projectId, $versionId),
            'curseforge' => $this->curseForge($projectId, $versionId),
            'ftb' => $this->ftb($projectId, $versionId),
            default => throw new ProviderException('This source is not available'),
        };
        if ($plan['minecraft'] === '') {
            throw new ProviderException('The modpack does not name its Minecraft version');
        }
        if (count($plan['downloads']) > self::MAX_FILES) {
            throw new ProviderException('The modpack has too many files');
        }
        [$type, $version] = $plan['loader'];
        $plan['loader'] = $type === ''
            ? $this->catalog->loader('vanilla', $plan['minecraft'], $plan['minecraft'])
            : $this->catalog->loader($type, $plan['minecraft'], $version);
        $plan['loader_name'] = $type === '' ? 'vanilla' : $type;
        $plan['files'] = array_column($plan['downloads'], 'path');

        return $plan;
    }

    /** Server files and target versions from a modrinth.index.json. */
    public static function modrinthIndex(array $index): array
    {
        if (($index['game'] ?? '') !== 'minecraft' || !is_array($index['files'] ?? null)) {
            throw new ProviderException('This is not a Minecraft modpack');
        }
        $downloads = [];
        foreach ($index['files'] as $file) {
            if (($file['env']['server'] ?? 'required') === 'unsupported') {
                continue;
            }
            $url = null;
            foreach ($file['downloads'] ?? [] as $candidate) {
                if (InstallScript::safeUrl($candidate) !== null && in_array(strtolower((string) parse_url($candidate, PHP_URL_HOST)), self::MODRINTH_HOSTS, true)) {
                    $url = $candidate;
                    break;
                }
            }
            $path = InstallScript::safePath($file['path'] ?? null);
            if ($url === null || $path === null) {
                throw new ProviderException('The modpack lists a file that cannot be installed safely');
            }
            $downloads[] = ['url' => $url, 'path' => $path, 'algo' => 'sha512', 'sum' => (string) ($file['hashes']['sha512'] ?? '')];
        }
        $loader = ['', ''];
        foreach (self::MODRINTH_LOADERS as $key => $type) {
            if (isset($index['dependencies'][$key])) {
                $loader = [$type, (string) $index['dependencies'][$key]];
            }
        }

        return ['downloads' => $downloads, 'minecraft' => (string) ($index['dependencies']['minecraft'] ?? ''), 'loader' => $loader];
    }

    /** Files and target versions from the manifest.json of a CurseForge modpack. */
    public static function curseForgeManifest(array $manifest): array
    {
        $loader = ['', ''];
        foreach ($manifest['minecraft']['modLoaders'] ?? [] as $entry) {
            if (preg_match('/^(neoforge|forge|fabric|quilt)-(.+)$/', (string) ($entry['id'] ?? ''), $match) === 1 && ($loader[0] === '' || ($entry['primary'] ?? false))) {
                // "neoforge-1.20.1-47.1.79" repeats the Minecraft version.
                $loader = [$match[1], (string) preg_replace('/^' . preg_quote((string) ($manifest['minecraft']['version'] ?? ''), '/') . '-/', '', $match[2])];
            }
        }
        $files = [];
        foreach ($manifest['files'] ?? [] as $file) {
            if ($file['required'] ?? true) {
                $files[(int) $file['fileID']] = (int) $file['projectID'];
            }
        }

        return [
            'minecraft' => (string) ($manifest['minecraft']['version'] ?? ''),
            'loader' => $loader,
            'files' => $files,
            'overrides' => InstallScript::safePath($manifest['overrides'] ?? 'overrides') ?? 'overrides',
        ];
    }

    private function modrinth(string $projectId, string $versionId): array
    {
        $source = new ModrinthContent(ContentSource::MODPACK);
        $version = $source->version($versionId);
        if (($version['project_id'] ?? '') !== $projectId) {
            throw new ProviderException('This version belongs to another modpack');
        }
        $file = ModrinthContent::primaryFile($version) ?? throw new ProviderException('This version has no download');
        $index = self::modrinthIndex($this->readFromPack((string) $file['url'], 'modrinth.index.json'));

        return [
            ...$index,
            'name' => (string) ($source->projects([$projectId])[$projectId]['title'] ?? $projectId),
            'version_name' => (string) (($version['name'] ?? '') ?: $version['version_number']),
            'pack' => [
                'url' => (string) $file['url'],
                'algo' => 'sha512',
                'sum' => (string) ($file['hashes']['sha512'] ?? ''),
                'kind' => 'overrides',
                'folders' => ['overrides', 'server-overrides'],
            ],
            'skipped' => [],
        ];
    }

    private function curseForge(string $projectId, string $versionId): array
    {
        $source = new CurseForgeContent(ContentSource::MODPACK);
        $project = $source->project($projectId);
        $file = $source->file($projectId, $versionId);
        $url = CurseForgeContent::downloadUrl($file) ?? throw new ProviderException('The author of this modpack only allows downloads on CurseForge');
        $manifest = self::curseForgeManifest($this->readFromPack($url, 'manifest.json'));
        $plan = [
            'name' => (string) ($project['name'] ?? $projectId),
            'version_name' => (string) ($file['displayName'] ?? $versionId),
            'minecraft' => $manifest['minecraft'],
            'loader' => $manifest['loader'],
            'downloads' => [],
            'skipped' => [],
        ];

        // Authors can upload a pack without the mods that only work in the game client.
        $serverPack = (int) ($file['serverPackFileId'] ?? 0);
        if ($serverPack > 0) {
            $server = $source->file($projectId, (string) $serverPack);
            $serverUrl = CurseForgeContent::downloadUrl($server);
            if ($serverUrl !== null) {
                return [...$plan, 'pack' => ['url' => $serverUrl, 'algo' => 'sha1', 'sum' => (string) CurseForgeContent::sha1($server), 'kind' => 'server']];
            }
        }

        $projects = $source->projects(array_values($manifest['files']));
        foreach ($source->files(array_keys($manifest['files'])) as $id => $mod) {
            $modProject = $projects[$manifest['files'][$id] ?? 0] ?? [];
            $folder = match ((int) ($modProject['classId'] ?? 6)) {
                6 => 'mods',
                // Resource packs, shaders and worlds are nothing a server loads.
                12, 6552, 17 => null,
                6945 => 'datapacks',
                default => 'mods',
            };
            if ($folder === null || self::clientOnly($mod)) {
                continue;
            }
            $modUrl = CurseForgeContent::downloadUrl($mod);
            $path = InstallScript::safePath($folder . '/' . ($mod['fileName'] ?? ''));
            if ($modUrl === null || $path === null) {
                $plan['skipped'][] = [
                    'name' => (string) ($mod['fileName'] ?? $modProject['name'] ?? $id),
                    'url' => isset($modProject['links']['websiteUrl']) ? $modProject['links']['websiteUrl'] . '/files/' . $id : null,
                ];
                continue;
            }
            $plan['downloads'][] = ['url' => $modUrl, 'path' => $path, 'algo' => 'sha1', 'sum' => (string) CurseForgeContent::sha1($mod)];
        }

        return [...$plan, 'pack' => [
            'url' => $url,
            'algo' => 'sha1',
            'sum' => (string) CurseForgeContent::sha1($file),
            'kind' => 'overrides',
            'folders' => [$manifest['overrides']],
        ]];
    }

    private function ftb(string $projectId, string $versionId): array
    {
        $source = new FtbContent();
        $version = $source->version($projectId, $versionId);
        $targets = FtbContent::targets($version['targets'] ?? []);
        $downloads = [];
        $skipped = [];
        foreach ($version['files'] ?? [] as $file) {
            if ($file['clientonly'] ?? false) {
                continue;
            }
            $path = InstallScript::safePath(trim((string) ($file['path'] ?? ''), '/') . '/' . ($file['name'] ?? ''));
            $url = InstallScript::safeUrl($file['url'] ?? '') ?? InstallScript::safeUrl($file['mirrors'][0] ?? '');
            if ($path === null || $url === null) {
                $skipped[] = ['name' => (string) ($file['name'] ?? '?'), 'url' => null];
                continue;
            }
            $downloads[] = ['url' => $url, 'path' => $path, 'algo' => 'sha1', 'sum' => (string) ($file['sha1'] ?? '')];
        }

        return [
            'name' => $source->name($projectId),
            'version_name' => (string) ($version['name'] ?? $versionId),
            'minecraft' => $targets['minecraft'],
            'loader' => [$targets['loader'], $targets['loader_version']],
            'pack' => null,
            'downloads' => $downloads,
            'skipped' => $skipped,
        ];
    }

    /** CurseForge tags files with "Client" and "Server"; without a tag nothing is known. */
    private static function clientOnly(array $file): bool
    {
        $tags = $file['gameVersions'] ?? [];

        return in_array('Client', $tags, true) && !in_array('Server', $tags, true);
    }

    /** One JSON file out of a modpack archive. */
    private function readFromPack(string $url, string $name): array
    {
        if (InstallScript::safeUrl($url) === null) {
            throw new ProviderException('This modpack has no safe download');
        }
        $temp = (string) tempnam(sys_get_temp_dir(), 'fppack');
        try {
            (new Client(['timeout' => 300, 'connect_timeout' => 10, 'headers' => ['User-Agent' => ContentSource::userAgent()]]))->get($url, [
                'sink' => $temp,
                'progress' => static function (int | float $total, int | float $loaded): void {
                    if (max($total, $loaded) > self::MAX_PACK_BYTES) {
                        throw new ProviderException('The modpack is too big');
                    }
                },
            ]);
            $zip = new \ZipArchive();
            if ($zip->open($temp) !== true) {
                throw new ProviderException('The modpack could not be opened');
            }
            $size = $zip->statName($name)['size'] ?? 0;
            $content = $size > 0 && $size < 33554432 ? $zip->getFromName($name) : false;
            $zip->close();
            $data = is_string($content) ? json_decode($content, true) : null;
            if (!is_array($data)) {
                throw new ProviderException('The modpack has no ' . $name);
            }

            return $data;
        } catch (GuzzleException $e) {
            throw new ProviderException('The modpack could not be downloaded', 0, $e);
        } finally {
            @unlink($temp);
        }
    }
}
