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

use App\App;
use RateLimit\Rate;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouteCollection;
use App\Controllers\User\Server\MinecraftPluginController;
use App\Controllers\User\Server\MinecraftDatapackController;

return function (RouteCollection $routes): void {
    $register = static function (string $name, string $path, string $method, callable $handler, int $perMinute) use ($routes): void {
        App::getInstance(true)->registerServerRoute(
            $routes,
            'user-server-' . $name,
            '/api/user/servers/{uuidShort}/' . $path,
            static fn (Request $request, array $args) => $handler($request, (string) ($args['uuidShort'] ?? ''), (int) ($args['id'] ?? 0)),
            'uuidShort',
            [$method],
            Rate::perMinute($perMinute),
            'user-server-' . $name,
        );
    };

    $plugins = static fn (string $action): callable => static fn (Request $request, string $server, int $id) => (new MinecraftPluginController())->{$action}($request, $server, $id);
    $register('minecraft-plugins-options', 'minecraft-plugins/options', 'GET', $plugins('options'), 60);
    $register('minecraft-plugins-search', 'minecraft-plugins/search', 'GET', $plugins('search'), 60);
    $register('minecraft-plugins-versions', 'minecraft-plugins/versions', 'GET', $plugins('versions'), 60);
    $register('minecraft-plugins-installed', 'minecraft-plugins/installed', 'GET', $plugins('installed'), 60);
    // One request per plugin file that is not known yet.
    $register('minecraft-plugins-check', 'minecraft-plugins/installed/check', 'POST', $plugins('check'), 240);
    $register('minecraft-plugins-install', 'minecraft-plugins/install', 'POST', $plugins('install'), 20);
    $register('minecraft-plugins-update', 'minecraft-plugins/installed/{id}/update', 'POST', $plugins('update'), 20);
    $register('minecraft-plugins-delete', 'minecraft-plugins/installed/{id}', 'DELETE', $plugins('delete'), 20);

    $datapacks = static fn (string $action): callable => static fn (Request $request, string $server) => (new MinecraftDatapackController())->{$action}($request, $server);
    $register('minecraft-datapacks-options', 'minecraft-datapacks/options', 'GET', $datapacks('options'), 30);
    $register('minecraft-datapacks-packs', 'minecraft-datapacks/packs', 'GET', $datapacks('packs'), 60);
    // One request per visible pack icon.
    $register('minecraft-datapacks-image', 'minecraft-datapacks/image', 'GET', $datapacks('image'), 1200);
    $register('minecraft-datapacks-install', 'minecraft-datapacks/install', 'POST', $datapacks('install'), 10);
};
