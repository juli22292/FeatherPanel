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

use GuzzleHttp\Exception\GuzzleException;
use App\Services\MinecraftTools\MinecraftTools;
use App\Services\MinecraftTools\Providers\ProviderException;

final class CurseForgeContent extends ContentSource
{
    private const CLASS_IDS = [self::MOD => 6, self::MODPACK => 4471];
    private const LOADER_IDS = ['forge' => 1, 'fabric' => 4, 'quilt' => 5, 'neoforge' => 6];
    private const SORT_FIELDS = ['relevance' => 2, 'downloads' => 6, 'updated' => 3];
    private const CHANNELS = [1 => 'release', 2 => 'beta', 3 => 'alpha'];

    public function __construct(string $type)
    {
        parent::__construct($type, 'https://api.curseforge.com/v1/', ['X-API-Key' => MinecraftTools::curseForgeKey()]);
    }

    public function search(string $query, string $minecraft, string $loader, string $sort, int $page): array
    {
        // CurseForge only serves the first 10,000 results.
        $lastPage = intdiv(10000, self::PAGE_SIZE);
        $data = $this->json('mods/search', [
            'gameId' => 432,
            'classId' => self::CLASS_IDS[$this->type],
            'searchFilter' => $query,
            'gameVersion' => $minecraft,
            // The loader filter only works together with a version.
            'modLoaderType' => $minecraft === '' ? null : (self::LOADER_IDS[$loader] ?? null),
            'sortField' => self::SORT_FIELDS[$sort],
            'sortOrder' => 'desc',
            'index' => (min($page, $lastPage) - 1) * self::PAGE_SIZE,
            'pageSize' => self::PAGE_SIZE,
        ], 5);

        return [
            'projects' => array_map(static fn (array $mod): array => [
                'id' => (string) $mod['id'],
                'name' => (string) $mod['name'],
                'short_description' => (string) ($mod['summary'] ?? ''),
                'url' => (string) ($mod['links']['websiteUrl'] ?? 'https://www.curseforge.com/minecraft'),
                'icon_url' => $mod['logo']['thumbnailUrl'] ?? null,
                'downloads' => (int) ($mod['downloadCount'] ?? 0),
                'updated_at' => $mod['dateModified'] ?? null,
            ], $data['data'] ?? []),
            'total' => min($lastPage * self::PAGE_SIZE, (int) ($data['pagination']['totalCount'] ?? 0)),
        ];
    }

    public function versions(string $projectId, string $minecraft = '', string $loader = ''): array
    {
        $files = $this->json('mods/' . self::segment($projectId) . '/files', [
            'gameVersion' => $minecraft,
            'modLoaderType' => self::LOADER_IDS[$loader] ?? null,
            'pageSize' => 50,
        ])['data'] ?? [];

        return array_map(static function (array $file): array {
            // CurseForge mixes loaders and sides into the game versions.
            $tags = $file['gameVersions'] ?? [];

            return [
                'id' => (string) $file['id'],
                'name' => (string) ($file['displayName'] ?? $file['fileName']),
                'game_versions' => array_values(preg_grep('/^\d/', $tags) ?: []),
                'loaders' => array_values(array_intersect(self::LOADERS, array_map('strtolower', $tags))),
                'channel' => self::CHANNELS[$file['releaseType'] ?? 1] ?? 'release',
                'date' => $file['fileDate'] ?? null,
            ];
        }, $files);
    }

    public function project(string $projectId): array
    {
        return $this->json('mods/' . self::segment($projectId), [], 60)['data'] ?? [];
    }

    public function file(string $projectId, string $fileId): array
    {
        return $this->json('mods/' . self::segment($projectId) . '/files/' . self::segment($fileId), [], 60)['data'] ?? [];
    }

    /** @return array<int, array> file ID => file */
    public function files(array $fileIds): array
    {
        return $this->bulk('mods/files', 'fileIds', $fileIds);
    }

    /** @return array<int, array> project ID => project */
    public function projects(array $projectIds): array
    {
        return $this->bulk('mods', 'modIds', $projectIds);
    }

    /** Download address of a file, or null when its author turned off downloads by other programs. */
    public static function downloadUrl(array $file): ?string
    {
        $url = (string) ($file['downloadUrl'] ?? '');

        return $url === '' ? null : str_replace('//edge.forgecdn.net/', '//mediafiles.forgecdn.net/', $url);
    }

    public static function sha1(array $file): ?string
    {
        foreach ($file['hashes'] ?? [] as $hash) {
            if (($hash['algo'] ?? 0) === 1) {
                return (string) $hash['value'];
            }
        }

        return null;
    }

    private function bulk(string $path, string $key, array $ids): array
    {
        $found = [];
        try {
            foreach (array_chunk(array_values(array_unique($ids)), 200) as $chunk) {
                $response = $this->http->post($path, ['json' => [$key => $chunk]]);
                foreach (json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)['data'] ?? [] as $item) {
                    $found[(int) $item['id']] = $item;
                }
            }
        } catch (GuzzleException | \JsonException $e) {
            throw new ProviderException('CurseForge did not answer', 0, $e);
        }

        return $found;
    }
}
