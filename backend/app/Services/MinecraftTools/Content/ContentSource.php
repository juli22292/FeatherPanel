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

namespace App\Services\MinecraftTools\Content;

use App\Cache\Cache;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use App\Services\MinecraftTools\MinecraftTools;
use App\Services\MinecraftTools\Providers\ProviderException;

/**
 * A site with mods or modpacks.
 *
 * Projects: id, name, short_description, url, icon_url, downloads, updated_at.
 * Versions: id, name, game_versions, loaders, channel, date.
 */
abstract class ContentSource
{
    public const MOD = 'mod';
    public const MODPACK = 'modpack';
    public const LOADERS = ['fabric', 'forge', 'neoforge', 'quilt'];
    public const SORTS = ['relevance', 'downloads', 'updated'];
    public const PAGE_SIZE = 24;

    protected Client $http;

    public function __construct(protected readonly string $type, string $baseUri, array $headers = [])
    {
        $this->http = new Client([
            'base_uri' => $baseUri,
            'timeout' => 20,
            'connect_timeout' => 10,
            'headers' => ['User-Agent' => self::userAgent(), 'Accept' => 'application/json', ...$headers],
        ]);
    }

    public static function make(string $source, string $type): self
    {
        return match (true) {
            $source === 'modrinth' => new ModrinthContent($type),
            $source === 'curseforge' && MinecraftTools::curseForgeKey() !== '' => new CurseForgeContent($type),
            $source === 'ftb' && $type === self::MODPACK => new FtbContent(),
            default => throw new ProviderException('This source is not available'),
        };
    }

    public static function userAgent(): string
    {
        return 'FeatherPanel/' . (defined('APP_VERSION') ? ltrim((string) APP_VERSION, 'v') : '1') . ' (https://github.com/juli22292/FeatherPanel)';
    }

    /** @return array{projects: list<array>, total: int} */
    abstract public function search(string $query, string $minecraft, string $loader, string $sort, int $page): array;

    /** @return list<array> newest first */
    abstract public function versions(string $projectId, string $minecraft = '', string $loader = ''): array;

    /** GET a JSON document, cached for $minutes. */
    protected function json(string $path, array $query = [], int $minutes = 10): array
    {
        $query = array_filter($query, static fn ($value): bool => $value !== null && $value !== '');
        $key = 'mctools:content:' . hash('sha256', static::class . $path . json_encode($query));
        $cached = $minutes > 0 ? Cache::get($key) : null;
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $data = json_decode((string) $this->http->get($path, ['query' => $query])->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (GuzzleException | \JsonException $e) {
            throw new ProviderException('The source did not answer', 0, $e);
        }
        if (!is_array($data)) {
            throw new ProviderException('The source sent an unexpected answer');
        }
        if ($minutes > 0) {
            Cache::put($key, $data, $minutes);
        }

        return $data;
    }

    /** One part of a URL path, so an ID can never address another endpoint. */
    protected static function segment(string $id): string
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,100}$/', $id) !== 1) {
            throw new ProviderException('Invalid ID');
        }

        return $id;
    }
}
