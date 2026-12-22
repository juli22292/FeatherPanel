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
use App\Services\MinecraftTools\MinecraftTools;
use GuzzleHttp\Exception\GuzzleException;

enum CurseForgeSortField: int
{
    case Featured = 1;
    case Popularity = 2;
    case LastUpdated = 3;
    case Name = 4;
    case Author = 5;
    case TotalDownloads = 6;
    case Category = 7;
    case GameVersion = 8;
    case EarlyAccess = 9;
    case FeaturedReleased = 10;
    case ReleasedDate = 11;
    case Rating = 12;
}

class CurseForgePluginService extends AbstractPluginService
{
    public const CURSEFORGE_MINECRAFT_GAME_ID = 432;
    public const CURSEFORGE_MINECRAFT_PLUGINS_CLASS_ID = 5;

    protected Client $client;
    protected string $apiKey;

    public function __construct()
    {
        parent::__construct();

        $this->apiKey = MinecraftTools::curseForgeKey();

        if (empty($this->apiKey)) {
            throw new ProviderException('CurseForge API key is not set');
        }

        $this->client = new Client([
            'headers' => [
                'User-Agent' => $this->userAgent,
                'X-API-Key' => $this->apiKey,
            ],
            'base_uri' => 'https://api.curseforge.com/v1/',
            'timeout' => 10,
        ]);
    }

    public function search(array $filters): array
    {
        $query = $filters['searchQuery'] ?? '';
        $pageSize = $filters['pageSize'] ?? 50;
        $page = $filters['page'] ?? 1;
        $minecraftVersion = $filters['minecraftVersion'] ?? null;

        try {
            $response = $this->client->get('mods/search', [
                'query' => [
                    'index' => ($page - 1) * $pageSize,
                    'pageSize' => $pageSize,
                    'gameId' => self::CURSEFORGE_MINECRAFT_GAME_ID,
                    'classId' => self::CURSEFORGE_MINECRAFT_PLUGINS_CLASS_ID,
                    'gameVersion' => $minecraftVersion,
                    'searchFilter' => $query,
                    'sortField' => CurseForgeSortField::Popularity->value,
                    'sortOrder' => 'desc',
                ],
            ]);

            $data = json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            App::getInstance(true)->getLogger()->error('Failed to fetch CurseForge plugins: ' . $e->getMessage());

            throw new ProviderException('CurseForge is not reachable right now', 0, $e);
        }

        $plugins = [];

        foreach ($data['data'] ?? [] as $curseforgePlugin) {
            $plugins[] = [
                'id' => (string) $curseforgePlugin['id'],
                'name' => $curseforgePlugin['name'],
                'short_description' => $curseforgePlugin['summary'],
                'url' => $curseforgePlugin['links']['websiteUrl'],
                'icon_url' => $curseforgePlugin['logo']['thumbnailUrl'] ?? null,
                'external_url' => null,
            ];
        }

        // CurseForge API limit: index + pageSize <= 10000
        $maximumPage = (int) ((10000 - $pageSize) / $pageSize) + 1;

        return [
            'data' => $plugins,
            'total' => min($maximumPage * $pageSize, $data['pagination']['totalCount'] ?? 0),
        ];
    }

    public function versions(string $pluginId, ?string $pluginLoader = null, ?string $minecraftVersion = null): array
    {
        try {
            $response = $this->client->get('mods/' . rawurlencode($pluginId) . '/files', [
                'query' => array_filter(['gameVersion' => $minecraftVersion, 'pageSize' => 50]),
            ]);
            $data = json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            App::getInstance(true)->getLogger()->error('Failed to fetch CurseForge plugin versions: ' . $e->getMessage());

            throw new ProviderException('CurseForge is not reachable right now', 0, $e);
        }

        $versions = [];

        foreach ($data['data'] ?? [] as $version) {
            $versions[] = [
                'id' => (string) $version['id'],
                'name' => $version['displayName'],
                'game_versions' => $version['gameVersions'] ?? [],
                'download_url' => $version['downloadUrl'] ?? '',
            ];
        }

        return $versions;
    }

    public function getDownloadDetails(string $pluginId, string $versionId): array
    {
        try {
            $response = $this->client->get('mods/' . rawurlencode($pluginId) . '/files/' . rawurlencode($versionId));
            $data = json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            App::getInstance(true)->getLogger()->error('Failed to fetch CurseForge plugin download details: ' . $e->getMessage());
            throw new ProviderException('Failed to fetch plugin download details');
        }

        $file = $data['data'];
        // Authors can turn off third-party downloads; CurseForge then sends no URL.
        $downloadUrl = str_replace('//edge.forgecdn.net/', '//mediafiles.forgecdn.net/', (string) ($file['downloadUrl'] ?? ''));

        return [
            'downloadUrl' => $downloadUrl,
            'fileName' => $file['fileName'] ?? null,
        ];
    }
}
