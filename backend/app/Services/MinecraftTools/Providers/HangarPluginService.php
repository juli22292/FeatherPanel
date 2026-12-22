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

class HangarPluginService extends AbstractPluginService
{
    public const MAX_PAGE_SIZE = 25;
    protected Client $client;

    public function __construct()
    {
        parent::__construct();

        $this->client = new Client([
            'headers' => [
                'User-Agent' => $this->userAgent,
            ],
            'base_uri' => 'https://hangar.papermc.io/api/v1/',
            'timeout' => 10,
        ]);
    }

    public function search(array $filters): array
    {
        $query = $filters['searchQuery'] ?? '';
        $pageSize = min($filters['pageSize'] ?? 25, self::MAX_PAGE_SIZE);
        $page = $filters['page'] ?? 1;

        try {
            $response = $this->client->get('projects', [
                'query' => [
                    'limit' => $pageSize,
                    'offset' => ($page - 1) * $pageSize,
                    'query' => empty($query) ? null : $query,
                    // Without a search the newest projects would come first.
                    'sort' => empty($query) ? '-downloads' : null,
                ],
            ]);

            $data = json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            App::getInstance(true)->getLogger()->error('Failed to fetch Hangar plugins: ' . $e->getMessage());

            throw new ProviderException('Hangar is not reachable right now', 0, $e);
        }

        $plugins = [];

        foreach ($data['result'] ?? [] as $hangarPlugin) {
            $plugins[] = [
                'id' => $hangarPlugin['namespace']['slug'],
                'name' => $hangarPlugin['name'],
                'short_description' => $hangarPlugin['description'] ?? '',
                'url' => 'https://hangar.papermc.io/' . $hangarPlugin['namespace']['owner'] . '/' . $hangarPlugin['namespace']['slug'],
                'icon_url' => $hangarPlugin['avatarUrl'] ?? null,
                'external_url' => null,
            ];
        }

        return [
            'data' => $plugins,
            'total' => $data['pagination']['count'] ?? 0,
        ];
    }

    public function versions(string $pluginId, ?string $pluginLoader = null, ?string $minecraftVersion = null): array
    {
        try {
            $response = $this->client->get('projects/' . rawurlencode($pluginId) . '/versions', [
                'query' => [
                    'limit' => 25,
                    'offset' => 0,
                ],
            ]);

            $data = json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            App::getInstance(true)->getLogger()->error('Failed to fetch Hangar plugin versions: ' . $e->getMessage());

            throw new ProviderException('Hangar is not reachable right now', 0, $e);
        }

        $platformFilter = match ($pluginLoader) {
            null, '' => null,
            'velocity' => 'VELOCITY',
            'bungeecord', 'waterfall' => 'WATERFALL',
            default => 'PAPER',
        };
        $versions = [];

        foreach ($data['result'] ?? [] as $version) {
            foreach ($version['downloads'] as $platform => $download) {
                if (self::downloadUrl($download) === '') {
                    continue;
                }
                if ($platformFilter !== null && $platform !== $platformFilter) {
                    continue;
                }
                $gameVersions = $version['platformDependencies'][$platform] ?? [];
                if (!empty($minecraftVersion) && $gameVersions !== [] && !in_array($minecraftVersion, $gameVersions, true)) {
                    continue;
                }
                $versions[] = [
                    'id' => $platform . '-' . $version['name'],
                    'name' => $version['name'] . ' (' . $platform . ')',
                    'game_versions' => $gameVersions,
                    'download_url' => self::downloadUrl($download),
                ];
            }
        }

        return $versions;
    }

    public function getDownloadDetails(string $pluginId, string $versionId): array
    {
        $parts = explode('-', $versionId, 2);
        $platform = $parts[0] ?? '';
        $versionName = $parts[1] ?? $versionId;

        try {
            $response = $this->client->get('projects/' . rawurlencode($pluginId) . '/versions/' . rawurlencode($versionName));
            $data = json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            App::getInstance(true)->getLogger()->error('Failed to fetch Hangar plugin download details: ' . $e->getMessage());
            throw new ProviderException('Failed to fetch plugin download details');
        }

        $file = $data['downloads'][$platform] ?? null;
        if (!$file) {
            throw new ProviderException('Platform not found for version');
        }

        return [
            'downloadUrl' => self::downloadUrl($file),
            'fileName' => $file['fileInfo']['name'] ?? null,
        ];
    }

    /** The project a file belongs to and, for its newer versions, the version; null when Hangar does not know the file. */
    public function findByHash(string $sha256): ?array
    {
        $response = $this->client->get('versions/hash/' . $sha256, ['http_errors' => false]);
        if ($response->getStatusCode() === 404) {
            return null;
        }
        $project = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !isset($project['namespace']['slug'], $project['namespace']['owner'])) {
            throw new ProviderException('Hangar is not reachable right now');
        }
        $slug = $project['namespace']['slug'];
        $found = [
            'provider' => PluginProvider::Hangar->value,
            'name' => $project['name'] ?? $slug,
            'url' => 'https://hangar.papermc.io/' . $project['namespace']['owner'] . '/' . $slug,
        ];
        $versions = json_decode((string) $this->client->get('projects/' . rawurlencode($slug) . '/versions', ['query' => ['limit' => 25, 'offset' => 0]])->getBody(), true);
        foreach ($versions['result'] ?? [] as $version) {
            foreach ($version['downloads'] ?? [] as $platform => $download) {
                if (strtolower((string) ($download['fileInfo']['sha256Hash'] ?? '')) === $sha256) {
                    return [
                        ...$found,
                        'plugin_id' => $slug,
                        'version_id' => $platform . '-' . $version['name'],
                        'version_name' => $version['name'] . ' (' . $platform . ')',
                    ];
                }
            }
        }

        return $found;
    }

    /** Empty when the version is only linked on another website. */
    private static function downloadUrl(array $file): string
    {
        $external = (string) ($file['externalUrl'] ?? '');

        return $file['downloadUrl'] ?? (self::isJar($external) ? $external : '');
    }
}
