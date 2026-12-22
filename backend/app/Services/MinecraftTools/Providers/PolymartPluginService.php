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

class PolymartPluginService extends AbstractPluginService
{
    public const MAX_PAGE_SIZE = 50;
    protected Client $client;

    public function __construct()
    {
        parent::__construct();

        $this->client = new Client([
            'headers' => [
                'User-Agent' => $this->userAgent,
            ],
            'base_uri' => 'https://api.polymart.org/v1/',
            'timeout' => 10,
        ]);
    }

    public function search(array $filters): array
    {
        $query = $filters['searchQuery'] ?? '';
        $pageSize = min($filters['pageSize'] ?? 50, self::MAX_PAGE_SIZE);
        $page = $filters['page'] ?? 1;
        $token = $filters['polymartToken'] ?? null;

        try {
            $response = $this->client->post('search', [
                'json' => [
                    'start' => ($page - 1) * $pageSize,
                    'limit' => $pageSize,
                    'premium' => $token ? null : '0', // Only show free resources for non-linked users
                    'token' => $token,
                    'query' => $query,
                ],
            ]);

            $data = json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            App::getInstance(true)->getLogger()->error('Failed to fetch Polymart plugins: ' . $e->getMessage());

            throw new ProviderException('Polymart is not reachable right now', 0, $e);
        }

        $plugins = [];

        foreach ($data['response']['result'] ?? [] as $polymartPlugin) {
            $plugins[] = [
                'id' => (string) $polymartPlugin['id'],
                'name' => $polymartPlugin['title'],
                'short_description' => $polymartPlugin['subtitle'] ?? '',
                'url' => $polymartPlugin['url'],
                'icon_url' => $polymartPlugin['thumbnailURL'] ?? null,
                'external_url' => ($polymartPlugin['canDownload'] ?? false) ? null : $polymartPlugin['url'],
            ];
        }

        return [
            'data' => $plugins,
            'total' => $data['response']['total'] ?? 0,
        ];
    }

    public function versions(string $pluginId, ?string $pluginLoader = null, ?string $minecraftVersion = null): array
    {
        try {
            $response = $this->client->post('getResourceUpdates', [
                'json' => [
                    'resource_id' => $pluginId,
                    'start' => 0,
                    'limit' => 50,
                ],
            ]);

            $data = json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            App::getInstance(true)->getLogger()->error('Failed to fetch Polymart plugin versions: ' . $e->getMessage());

            throw new ProviderException('Polymart is not reachable right now', 0, $e);
        }

        $versions = [];

        // Polymart only hands out the latest file, whatever version is asked for.
        foreach (array_slice($data['response']['updates'] ?? [], 0, 1) as $version) {
            $versionName = $version['version'];

            if (!empty($version['title']) && $version['title'] != $versionName) {
                $versionName .= ' - ' . $version['title'];
            }

            $versions[] = [
                'id' => (string) $version['id'],
                'name' => $versionName,
                'game_versions' => [],
            ];
        }

        return $versions;
    }

    public function getDownloadDetails(string $pluginId, string $versionId): array
    {
        // Free resources only: paid ones link to Polymart (external_url).
        $fileName = $this->fileName($this->getDownloadUrl($pluginId));
        if ($fileName !== null && !str_ends_with(strtolower($fileName), '.jar')) {
            // Polymart also offers maps, configurations and scripts.
            return ['downloadUrl' => ''];
        }
        // A new link, because looking up the name may have used up the first one.
        $downloadUrl = $this->getDownloadUrl($pluginId);

        return [
            'downloadUrl' => $downloadUrl,
            // Links end in ".../product/<id>/<name>/download".
            'fileName' => $fileName ?? basename(dirname((string) parse_url($downloadUrl, PHP_URL_PATH))),
        ];
    }

    /** The API does not tell the file name; the download itself does. */
    private function fileName(string $url): ?string
    {
        if (preg_match('#^https://([a-z0-9-]+\.)*(voxel\.shop|polymart\.org)/#i', $url) !== 1) {
            return null;
        }
        try {
            $header = $this->client->get($url, ['stream' => true])->getHeaderLine('Content-Disposition');
        } catch (GuzzleException) {
            return null;
        }

        return self::dispositionName($header);
    }

    public static function dispositionName(string $header): ?string
    {
        if (preg_match('/filename\*\s*=\s*[\w-]*\'[\w-]*\'([^;]+)/i', $header, $match) === 1) {
            return rawurldecode(trim($match[1], " \""));
        }

        return preg_match('/filename\s*=\s*(?:"([^"]+)"|([^;\s]+))/i', $header, $match) === 1 ? $match[2] ?? $match[1] : null;
    }

    public function getDownloadUrl(string $pluginId, ?string $token = null): string
    {
        try {
            $response = $this->client->post('getDownloadURL', [
                'json' => [
                    'resource_id' => $pluginId,
                    'token' => $token,
                ],
            ]);

            $data = json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            App::getInstance(true)->getLogger()->error('Failed to fetch Polymart download URL: ' . $e->getMessage());
            throw new ProviderException('Failed to fetch plugin download URL');
        }

        if (!($data['response']['success'] ?? false)) {
            throw new ProviderException('Could not get download URL for Polymart plugin');
        }

        $downloadUrl = $data['response']['result']['url'] ?? '';

        return $downloadUrl;
    }
}
