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
use App\Services\MinecraftTools\Providers\ProviderException;

final class ModrinthContent extends ContentSource
{
    public function __construct(string $type)
    {
        parent::__construct($type, 'https://api.modrinth.com/v2/');
    }

    public function search(string $query, string $minecraft, string $loader, string $sort, int $page): array
    {
        $facets = [['project_type:' . $this->type], ['server_side!=unsupported']];
        if ($minecraft !== '') {
            $facets[] = ['versions:' . $minecraft];
        }
        if ($loader !== '') {
            $facets[] = ['categories:' . $loader];
        }
        $data = $this->json('search', [
            'query' => $query,
            'facets' => json_encode($facets),
            'index' => $sort,
            'offset' => ($page - 1) * self::PAGE_SIZE,
            'limit' => self::PAGE_SIZE,
        ], 5);

        return [
            'projects' => array_map(fn (array $hit): array => [
                'id' => (string) $hit['project_id'],
                'name' => (string) $hit['title'],
                'short_description' => (string) ($hit['description'] ?? ''),
                'url' => 'https://modrinth.com/' . $this->type . '/' . rawurlencode((string) ($hit['slug'] ?? $hit['project_id'])),
                'icon_url' => ($hit['icon_url'] ?? null) ?: null,
                'downloads' => (int) ($hit['downloads'] ?? 0),
                'updated_at' => $hit['date_modified'] ?? null,
            ], $data['hits'] ?? []),
            'total' => (int) ($data['total_hits'] ?? 0),
        ];
    }

    public function versions(string $projectId, string $minecraft = '', string $loader = ''): array
    {
        return array_map(self::map(...), $this->rawVersions($projectId, $minecraft, $loader));
    }

    /** The unmapped version with its files and dependencies. */
    public function version(string $versionId): array
    {
        return $this->json('version/' . self::segment($versionId), [], 60);
    }

    public function newest(string $projectId, string $minecraft, string $loader): ?array
    {
        $versions = $this->rawVersions($projectId, $minecraft, $loader);
        foreach ($versions as $version) {
            if (($version['version_type'] ?? '') === 'release') {
                return $version;
            }
        }

        return $versions[0] ?? null;
    }

    /** @return array<string, array> project ID => project */
    public function projects(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids === [] ? [] : array_column($this->json('projects', ['ids' => json_encode(array_slice($ids, 0, 500))], 60), null, 'id');
    }

    /**
     * Look files up by their SHA-512.
     *
     * @return array<string, array> hash => version
     */
    public function byHash(array $hashes): array
    {
        if ($hashes === []) {
            return [];
        }
        try {
            $response = $this->http->post('version_files', ['json' => ['hashes' => array_values($hashes), 'algorithm' => 'sha512']]);

            return (array) json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (GuzzleException | \JsonException $e) {
            throw new ProviderException('Modrinth did not answer', 0, $e);
        }
    }

    /** The file Modrinth marks as the main download; others can be sources or extras. */
    public static function primaryFile(array $version): ?array
    {
        $files = $version['files'] ?? [];
        foreach ($files as $file) {
            if ($file['primary'] ?? false) {
                return $file;
            }
        }

        return $files[0] ?? null;
    }

    /** @return list<array> */
    private function rawVersions(string $projectId, string $minecraft, string $loader): array
    {
        return array_values($this->json('project/' . self::segment($projectId) . '/version', [
            'loaders' => $loader === '' ? null : json_encode([$loader]),
            'game_versions' => $minecraft === '' ? null : json_encode([$minecraft]),
        ]));
    }

    private static function map(array $version): array
    {
        return [
            'id' => (string) $version['id'],
            'name' => (string) (($version['name'] ?? '') ?: $version['version_number']),
            'game_versions' => $version['game_versions'] ?? [],
            'loaders' => array_values(array_intersect(self::LOADERS, $version['loaders'] ?? [])),
            'channel' => $version['version_type'] ?? 'release',
            'date' => $version['date_published'] ?? null,
        ];
    }
}
