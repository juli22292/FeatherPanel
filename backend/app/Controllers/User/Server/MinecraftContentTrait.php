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

namespace App\Controllers\User\Server;

use App\SubuserPermissions;
use App\Helpers\ApiResponse;
use App\Services\MinecraftTools\MinecraftTools;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\MinecraftTools\Content\ContentSource;

/** Search and version lists shared by the mod and modpack managers (constants TOOL and TYPE). */
trait MinecraftContentTrait
{
    public function search(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, self::TOOL, SubuserPermissions::FILE_READ);
        if ($server instanceof Response) {
            return $server;
        }
        $source = self::text($request, 'source', 20);
        if (!in_array($source, $this->sources(), true)) {
            return self::unknownSource();
        }
        $sort = self::text($request, 'sort', 20);
        $page = min(max($request->query->getInt('page', 1), 1), 400);

        try {
            $result = ContentSource::make($source, self::TYPE)->search(
                self::text($request, 'query', 100),
                self::minecraftVersion($request),
                self::loader($request),
                in_array($sort, ContentSource::SORTS, true) ? $sort : 'relevance',
                $page,
            );
        } catch (\Throwable $e) {
            return $this->failed($e, 'This source is not reachable right now', 'MINECRAFT_SOURCE_FAILED');
        }

        return ApiResponse::success([
            'projects' => $result['projects'],
            'pagination' => [
                'current_page' => $page,
                'per_page' => ContentSource::PAGE_SIZE,
                'total' => $result['total'],
                'total_pages' => max(1, (int) ceil($result['total'] / ContentSource::PAGE_SIZE)),
            ],
        ]);
    }

    public function versions(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, self::TOOL, SubuserPermissions::FILE_READ);
        if ($server instanceof Response) {
            return $server;
        }
        $source = self::text($request, 'source', 20);
        if (!in_array($source, $this->sources(), true)) {
            return self::unknownSource();
        }

        try {
            $versions = ContentSource::make($source, self::TYPE)->versions(
                self::text($request, 'project_id', 100),
                self::minecraftVersion($request),
                self::loader($request),
            );
        } catch (\Throwable $e) {
            return $this->failed($e, 'This source is not reachable right now', 'MINECRAFT_SOURCE_FAILED');
        }

        return ApiResponse::success(['versions' => array_slice($versions, 0, 200)]);
    }

    /** @return string[] */
    private function sources(): array
    {
        return MinecraftTools::usableProviders(MinecraftTools::settings(), self::TOOL);
    }

    private static function minecraftVersion(Request $request): string
    {
        $version = self::text($request, 'minecraft_version', 30);

        return preg_match('/^[0-9A-Za-z._-]+$/', $version) === 1 ? $version : '';
    }

    private static function loader(Request $request): string
    {
        $loader = self::text($request, 'loader', 20);

        return in_array($loader, ContentSource::LOADERS, true) ? $loader : '';
    }

    private static function unknownSource(): Response
    {
        return ApiResponse::error('This source is not available', 'MINECRAFT_SOURCE_UNAVAILABLE', 400);
    }
}
