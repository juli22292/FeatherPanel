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

class SpigotMCPluginService extends AbstractPluginService
{
    protected Client $client;

    public function __construct()
    {
        parent::__construct();

        $this->client = new Client([
            'headers' => [
                'User-Agent' => $this->userAgent,
            ],
            'base_uri' => 'https://api.spiget.org/v2/',
            'timeout' => 10,
        ]);
    }

    public function search(array $filters): array
    {
        $query = $filters['searchQuery'] ?? '';
        $pageSize = $filters['pageSize'] ?? 50;
        $page = $filters['page'] ?? 1;

        try {
            $endpoint = empty($query) ? 'resources/free' : ('search/resources/' . rawurlencode($query));
            $response = $this->client->get($endpoint, [
                'query' => [
                    'size' => $pageSize,
                    'page' => $page - 1, // Spiget API uses 0-based pagination
                    'sort' => '-downloads', // descending downloads
                ],
                'http_errors' => false,
            ]);

            // Spiget answers a search without matches with 404.
            if ($response->getStatusCode() === 404) {
                return ['data' => [], 'total' => 0];
            }
            if ($response->getStatusCode() !== 200) {
                throw new ProviderException('SpigotMC is not reachable right now');
            }

            $data = json_decode($response->getBody()->getContents(), true) ?: [];
        } catch (GuzzleException $e) {
            App::getInstance(true)->getLogger()->error('Failed to fetch SpigotMC plugins: ' . $e->getMessage());

            throw new ProviderException('SpigotMC is not reachable right now', 0, $e);
        }

        $plugins = [];

        foreach ($data as $spigotPlugin) {
            $iconUrl = null;
            if (!empty($spigotPlugin['icon']['url'])) {
                $iconUrl = 'https://www.spigotmc.org/' . ltrim($spigotPlugin['icon']['url'], '/');
            }

            $plugins[] = [
                'id' => (string) $spigotPlugin['id'],
                'name' => $spigotPlugin['name'],
                'short_description' => $spigotPlugin['tag'],
                'url' => 'https://www.spigotmc.org/resources/' . $spigotPlugin['id'],
                'icon_url' => $iconUrl,
                'external_url' => $this->getExternalUrl($spigotPlugin),
            ];
        }

        return [
            'data' => $plugins,
            // Spiget sends no total: a full page means there may be another one.
            'total' => ($page - 1) * $pageSize + count($plugins) + (count($plugins) === $pageSize ? 1 : 0),
        ];
    }

    public function versions(string $pluginId, ?string $pluginLoader = null, ?string $minecraftVersion = null): array
    {
        try {
            $response = $this->client->get('resources/' . rawurlencode($pluginId) . '/versions/latest');
            $data = json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            App::getInstance(true)->getLogger()->error('Failed to fetch SpigotMC plugin versions: ' . $e->getMessage());

            throw new ProviderException('SpigotMC is not reachable right now', 0, $e);
        }

        return [
            [
                'id' => (string) $data['id'],
                'name' => $data['name'],
                'game_versions' => [],
            ],
        ];
    }

    public function getDownloadDetails(string $pluginId, string $versionId): array
    {
        try {
            $response = $this->client->get('resources/' . rawurlencode($pluginId));
            $data = json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            App::getInstance(true)->getLogger()->error('Failed to fetch SpigotMC resource details: ' . $e->getMessage());
            throw new ProviderException('Failed to fetch plugin download details');
        }

        if ($this->getExternalUrl($data) !== null) {
            return ['downloadUrl' => ''];
        }
        $downloadUrl = $data['file']['externalUrl'] ?? '';
        if ($downloadUrl === '') {
            $endpoint = 'https://api.spiget.org/v2/resources/' . rawurlencode($pluginId) . '/download';
            $downloadUrl = $this->getRedirectUrl($this->client, $endpoint) ?? $endpoint;
        }
        $fileName = $data['name'] . '.jar';

        return [
            'downloadUrl' => $downloadUrl,
            'fileName' => $fileName,
        ];
    }

    protected function getExternalUrl(array $plugin): ?string
    {
        // If the plugin is premium/paid, redirect to product page
        if ($plugin['premium'] ?? false) {
            return 'https://www.spigotmc.org/resources/' . $plugin['id'];
        }

        // Hosted elsewhere: often a web page instead of a file. Hosted on SpigotMC: can also be a zip or a script.
        $installable = ($plugin['external'] ?? false)
            ? self::isJar((string) ($plugin['file']['externalUrl'] ?? ''))
            : strtolower((string) ($plugin['file']['type'] ?? '')) === '.jar';

        return $installable ? null : 'https://www.spigotmc.org/resources/' . $plugin['id'];
    }
}
