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

use GuzzleHttp\Client;

abstract class AbstractPluginService
{
    protected string $userAgent;

    public function __construct()
    {
        $appName = getenv('APP_NAME') ?: 'FeatherPanel';
        $appUrl = getenv('APP_URL') ?: 'https://featherpanel.com';
        $this->userAgent = "{$appName}/1.0 ({$appUrl})";
    }

    /**
     * Search for plugins.
     *
     * @param array $filters Search filters (searchQuery, pageSize, page, etc.)
     *
     * @return array{data: array, total: int} Plugins and total count
     */
    abstract public function search(array $filters): array;

    /**
     * Get versions for a specific plugin.
     *
     * @param string $pluginId Plugin ID
     * @param string|null $pluginLoader Plugin loader filter (bukkit, spigot, etc.)
     * @param string|null $minecraftVersion Minecraft version filter
     *
     * @return array Array of versions
     */
    abstract public function versions(string $pluginId, ?string $pluginLoader = null, ?string $minecraftVersion = null): array;

    /**
     * Get download details for a specific plugin version.
     *
     * @param string $pluginId Plugin ID
     * @param string $versionId Version ID
     *
     * @return array{downloadUrl: string, fileName?: string} Download URL and optional filename
     */
    abstract public function getDownloadDetails(string $pluginId, string $versionId): array;

    /** Authors can link any page as download; only a jar can be installed. */
    protected static function isJar(string $url): bool
    {
        return preg_match('#^https?://#i', $url) === 1 && str_ends_with(strtolower((string) parse_url($url, PHP_URL_PATH)), '.jar');
    }

    /**
     * Resolve one redirect of a provider's own download endpoint. Only call this with URLs
     * on the provider's host, never with addresses that plugin authors can choose.
     */
    protected function getRedirectUrl(Client $client, string $url): ?string
    {
        $response = $client->head($url, ['allow_redirects' => false, 'http_errors' => false]);
        $location = $response->getHeaderLine('Location');

        return preg_match('#^https?://#i', $location) === 1 ? $location : null;
    }
}
