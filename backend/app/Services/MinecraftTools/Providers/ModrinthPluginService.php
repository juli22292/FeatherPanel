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

namespace App\Services\MinecraftTools\Providers;

use App\App;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

class ModrinthPluginService extends AbstractPluginService
{
    protected Client $client;

    public function __construct()
    {
        parent::__construct();

        $this->client = new Client([
            'headers' => [
                'User-Agent' => $this->userAgent,
            ],
            'base_uri' => 'https://api.modrinth.com/v2/',
            'timeout' => 10,
        ]);
    }

    public function search(array $filters): array
    {
        $query = $filters['searchQuery'] ?? '';
        $pageSize = $filters['pageSize'] ?? 50;
        $page = $filters['page'] ?? 1;
        $minecraftVersion = $filters['minecraftVersion'] ?? null;
        $pluginLoader = $filters['pluginLoader'] ?? null;

        $facets = [['project_type:plugin'], ['server_side!=unsupported']];

        if (!empty($minecraftVersion)) {
            $facets[] = ['versions:' . $minecraftVersion];
        }

        if (!empty($pluginLoader)) {
            $facets[] = ['categories:' . $pluginLoader];
        }

        try {
            $response = $this->client->get('search', [
                'query' => [
                    'offset' => ($page - 1) * $pageSize,
                    'facets' => json_encode($facets),
                    'limit' => $pageSize,
                    'query' => $query,
                    'index' => 'relevance',
                ],
            ]);

            $data = json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            App::getInstance(true)->getLogger()->error('Failed to fetch Modrinth plugins: ' . $e->getMessage());

            throw new ProviderException('Modrinth is not reachable right now', 0, $e);
        }

        $plugins = [];

        foreach ($data['hits'] as $modrinthPlugin) {
            $plugins[] = [
                'id' => $modrinthPlugin['project_id'],
                'name' => $modrinthPlugin['title'],
                'short_description' => $modrinthPlugin['description'],
                'url' => 'https://modrinth.com/plugin/' . $modrinthPlugin['slug'],
                'icon_url' => $modrinthPlugin['icon_url'] ?? null,
                'external_url' => null,
            ];
        }

        return [
            'data' => $plugins,
            'total' => $data['total_hits'] ?? 0,
        ];
    }

    public function versions(string $pluginId, ?string $pluginLoader = null, ?string $minecraftVersion = null): array
    {
        $loaders = empty($pluginLoader) ? $this->getPluginLoaders() : [$pluginLoader];

        try {
            $response = $this->client->get('project/' . rawurlencode($pluginId) . '/version', [
                'query' => [
                    'loaders' => json_encode($loaders),
                    'game_versions' => empty($minecraftVersion) ? null : json_encode([$minecraftVersion]),
                ],
            ]);

            $data = json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            App::getInstance(true)->getLogger()->error('Failed to fetch Modrinth plugin versions: ' . $e->getMessage());

            throw new ProviderException('Modrinth is not reachable right now', 0, $e);
        }

        $versions = [];

        foreach ($data as $version) {
            $versions[] = [
                'id' => $version['id'],
                'name' => $version['name'],
                'game_versions' => $version['game_versions'] ?? [],
                'loaders' => $version['loaders'] ?? [],
                'stable' => ($version['version_type'] ?? 'release') === 'release',
                'download_url' => self::primaryFile($version['files'] ?? [])['url'] ?? '',
            ];
        }

        return $versions;
    }

    public function getDownloadDetails(string $pluginId, string $versionId): array
    {
        try {
            $response = $this->client->get('project/' . rawurlencode($pluginId) . '/version/' . rawurlencode($versionId));
            $data = json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            App::getInstance(true)->getLogger()->error('Failed to fetch Modrinth plugin download details: ' . $e->getMessage());
            throw new ProviderException('Failed to fetch plugin download details');
        }

        $file = self::primaryFile($data['files'] ?? []);
        if (!$file) {
            throw new ProviderException('No download file found for plugin');
        }

        return [
            'downloadUrl' => $file['url'],
            'fileName' => $file['filename'] ?? null,
        ];
    }

    /**
     * @return array<int, array{version: string, version_type: string, date: string}>
     */
    public function getMinecraftVersions(bool $includeSnapshots = false): array
    {
        $cacheKey = 'minecraftplugin:modrinth:game_versions:' . ($includeSnapshots ? 'all' : 'release');
        $cached = \App\Cache\Cache::get($cacheKey);

        if ($cached !== null) {
            return $cached;
        }

        try {
            $response = $this->client->get('tag/game_version');
            $data = json_decode($response->getBody()->getContents(), true);

            $versions = [];

            foreach ($data as $entry) {
                if (!$includeSnapshots && ($entry['version_type'] ?? '') !== 'release') {
                    continue;
                }

                $versions[] = [
                    'version' => $entry['version'],
                    'version_type' => $entry['version_type'] ?? 'release',
                    'date' => $entry['date'] ?? '',
                ];
            }

            \App\Cache\Cache::put($cacheKey, $versions, 24 * 60);

            return $versions;
        } catch (GuzzleException $e) {
            App::getInstance(true)->getLogger()->error('Failed to fetch Modrinth game versions: ' . $e->getMessage());

            return $this->getFallbackMinecraftVersions();
        }
    }

    /** The published version a file belongs to, or null when Modrinth does not know the file. */
    public function findByHash(string $sha1): ?array
    {
        $response = $this->client->get('version_file/' . $sha1, ['query' => ['algorithm' => 'sha1'], 'http_errors' => false]);
        if ($response->getStatusCode() === 404) {
            return null;
        }
        $version = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !isset($version['id'], $version['project_id'])) {
            throw new ProviderException('Modrinth is not reachable right now');
        }
        $project = json_decode((string) $this->client->get('project/' . rawurlencode($version['project_id']))->getBody(), true);

        return [
            'provider' => PluginProvider::Modrinth->value,
            'plugin_id' => $version['project_id'],
            'version_id' => $version['id'],
            'name' => $project['title'] ?? null,
            'version_name' => $version['name'] ?? $version['id'],
            'url' => 'https://modrinth.com/plugin/' . ($project['slug'] ?? $version['project_id']),
        ];
    }

    /** The file Modrinth marks as the main download; others can be sources or extras. */
    private static function primaryFile(array $files): ?array
    {
        foreach ($files as $file) {
            if ($file['primary'] ?? false) {
                return $file;
            }
        }

        return $files[0] ?? null;
    }

    protected function getPluginLoaders(): array
    {
        // Try to get from cache
        $cacheKey = 'minecraftplugin:modrinth:loaders';
        $cached = \App\Cache\Cache::get($cacheKey);

        if ($cached !== null) {
            return $cached;
        }

        try {
            $response = $this->client->get('tag/loader');
            $data = json_decode($response->getBody()->getContents(), true);

            $pluginLoaders = [];

            foreach ($data as $loader) {
                if (in_array('plugin', $loader['supported_project_types'] ?? [])) {
                    $pluginLoaders[] = $loader['name'];
                }
            }

            // Cache for 24 hours
            \App\Cache\Cache::put($cacheKey, $pluginLoaders, 24 * 60);

            return $pluginLoaders;
        } catch (GuzzleException $e) {
            App::getInstance(true)->getLogger()->error('Failed to fetch Modrinth plugin loaders: ' . $e->getMessage());

            return ['bukkit', 'spigot', 'paper', 'purpur', 'folia', 'sponge', 'velocity', 'bungeecord', 'waterfall'];
        }
    }

    /**
     * @return array<int, array{version: string, version_type: string, date: string}>
     */
    private function getFallbackMinecraftVersions(): array
    {
        $releases = [
            '26.1.2', '26.1.1', '26.1', '1.21.11', '1.21.10', '1.21.9', '1.21.8', '1.21.7', '1.21.6',
            '1.21.5', '1.21.4', '1.21.3', '1.21.2', '1.21.1', '1.21', '1.20.6', '1.20.5', '1.20.4',
            '1.20.3', '1.20.2', '1.20.1', '1.20', '1.19.4', '1.19.3', '1.19.2', '1.19.1', '1.19',
            '1.18.2', '1.18.1', '1.18', '1.17.1', '1.17', '1.16.5', '1.16.4', '1.16.3', '1.16.2',
            '1.16.1', '1.16', '1.15.2', '1.15.1', '1.15', '1.14.4', '1.14.3', '1.14.2', '1.14.1',
            '1.14', '1.13.2', '1.13.1', '1.13', '1.12.2', '1.12.1', '1.12', '1.11.2', '1.11.1',
            '1.11', '1.10.2', '1.10.1', '1.10', '1.9.4', '1.9.3', '1.9.2', '1.9.1', '1.9', '1.8.9',
            '1.8.8', '1.8.7', '1.8.6', '1.8.5', '1.8.4', '1.8.3', '1.8.2', '1.8.1', '1.8',
        ];

        return array_map(
            static fn (string $version) => ['version' => $version, 'version_type' => 'release', 'date' => ''],
            $releases
        );
    }
}
