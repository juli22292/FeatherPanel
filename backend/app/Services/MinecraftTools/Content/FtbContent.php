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

use App\Services\MinecraftTools\Providers\ProviderException;

/** Feed The Beast modpacks. The search only returns IDs, so the packs are loaded one by one and cached. */
final class FtbContent extends ContentSource
{
    public function __construct()
    {
        parent::__construct(self::MODPACK, 'https://api.feed-the-beast.com/v1/modpacks/public/');
    }

    public function search(string $query, string $minecraft, string $loader, string $sort, int $page): array
    {
        $ids = $query === ''
            ? $this->json('modpack/popular/installs/40', [], 360)['packs'] ?? []
            : $this->json('modpack/search/24', ['term' => $query], 30)['packs'] ?? [];
        $packs = [];
        foreach (array_slice($ids, 0, 40) as $id) {
            try {
                $pack = $this->pack((string) $id);
            } catch (ProviderException) {
                continue;
            }
            foreach ($pack['versions'] as $version) {
                if (($minecraft === '' || in_array($minecraft, $version['game_versions'], true))
                    && ($loader === '' || in_array($loader, $version['loaders'], true))) {
                    $packs[] = $pack;
                    break;
                }
            }
        }
        if ($sort !== 'relevance') {
            $key = $sort === 'downloads' ? 'downloads' : 'updated_at';
            usort($packs, static fn (array $a, array $b): int => $b[$key] <=> $a[$key]);
        }

        return [
            'projects' => array_map(static function (array $pack): array {
                unset($pack['versions']);

                return $pack;
            }, array_slice($packs, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE)),
            'total' => count($packs),
        ];
    }

    public function versions(string $projectId, string $minecraft = '', string $loader = ''): array
    {
        return array_values(array_filter(
            $this->pack($projectId)['versions'],
            static fn (array $version): bool => ($minecraft === '' || in_array($minecraft, $version['game_versions'], true))
                && ($loader === '' || in_array($loader, $version['loaders'], true)),
        ));
    }

    public function name(string $projectId): string
    {
        return $this->pack($projectId)['name'];
    }

    /** Files and targets of one version. */
    public function version(string $projectId, string $versionId): array
    {
        return $this->json('modpack/' . self::segment($projectId) . '/' . self::segment($versionId), [], 0);
    }

    /** @return array{minecraft: string, loader: string, loader_version: string} */
    public static function targets(array $targets): array
    {
        $found = ['minecraft' => '', 'loader' => '', 'loader_version' => ''];
        foreach ($targets as $target) {
            $name = strtolower((string) ($target['name'] ?? ''));
            if ($name === 'minecraft') {
                $found['minecraft'] = (string) $target['version'];
            } elseif (in_array($name, self::LOADERS, true)) {
                $found['loader'] = $name;
                $found['loader_version'] = (string) $target['version'];
            }
        }

        return $found;
    }

    private function pack(string $id): array
    {
        $key = 'mctools:ftb:' . self::segment($id);
        $cached = \App\Cache\Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $data = $this->json('modpack/' . $id, [], 0);
        if (!isset($data['name'], $data['versions'])) {
            throw new ProviderException('Feed The Beast does not know this modpack');
        }
        $icon = null;
        foreach ($data['art'] ?? [] as $art) {
            if (($art['type'] ?? '') === 'square') {
                $icon = $art['url'] ?? null;
            }
        }
        $versions = array_map(static function (array $version): array {
            $targets = self::targets($version['targets'] ?? []);

            return [
                'id' => (string) $version['id'],
                'name' => (string) $version['name'],
                'game_versions' => array_values(array_filter([$targets['minecraft']])),
                'loaders' => array_values(array_filter([$targets['loader']])),
                'channel' => strtolower((string) ($version['type'] ?? 'release')),
                'date' => gmdate('c', (int) ($version['updated'] ?? 0)),
            ];
        }, array_values(array_filter($data['versions'], static fn (array $version): bool => !($version['private'] ?? false))));
        usort($versions, static fn (array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);
        $pack = [
            'id' => $id,
            'name' => (string) $data['name'],
            'short_description' => (string) ($data['synopsis'] ?? ''),
            'url' => 'https://www.feed-the-beast.com/modpacks/' . $id,
            'icon_url' => $icon,
            'downloads' => (int) ($data['installs'] ?? 0),
            'updated_at' => gmdate('c', (int) ($data['updated'] ?? 0)),
            'versions' => $versions,
        ];
        \App\Cache\Cache::put($key, $pack, 720);

        return $pack;
    }
}
