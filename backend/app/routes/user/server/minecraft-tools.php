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
use App\Controllers\User\Server\MinecraftModController;
use App\Controllers\User\Server\MinecraftUtilsController;
use App\Controllers\User\Server\MinecraftPlayerController;
use App\Controllers\User\Server\MinecraftPluginController;
use App\Controllers\User\Server\MinecraftModpackController;
use App\Controllers\User\Server\MinecraftVersionController;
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

    $mods = static fn (string $action): callable => static fn (Request $request, string $server) => (new MinecraftModController())->{$action}($request, $server);
    $register('minecraft-mods-options', 'minecraft-mods/options', 'GET', $mods('options'), 60);
    $register('minecraft-mods-search', 'minecraft-mods/search', 'GET', $mods('search'), 60);
    $register('minecraft-mods-versions', 'minecraft-mods/versions', 'GET', $mods('versions'), 60);
    $register('minecraft-mods-installed', 'minecraft-mods/installed', 'GET', $mods('installed'), 60);
    $register('minecraft-mods-install', 'minecraft-mods/install', 'POST', $mods('install'), 20);
    $register('minecraft-mods-toggle', 'minecraft-mods/toggle', 'POST', $mods('toggle'), 60);
    $register('minecraft-mods-delete', 'minecraft-mods/delete', 'POST', $mods('delete'), 60);

    $modpacks = static fn (string $action): callable => static fn (Request $request, string $server) => (new MinecraftModpackController())->{$action}($request, $server);
    // Asked again every few seconds while an installation runs.
    $register('minecraft-modpacks-overview', 'minecraft-modpacks', 'GET', $modpacks('overview'), 60);
    $register('minecraft-modpacks-search', 'minecraft-modpacks/search', 'GET', $modpacks('search'), 60);
    $register('minecraft-modpacks-versions', 'minecraft-modpacks/versions', 'GET', $modpacks('versions'), 60);
    $register('minecraft-modpacks-install', 'minecraft-modpacks/install', 'POST', $modpacks('install'), 10);
    $register('minecraft-modpacks-remove', 'minecraft-modpacks/installs/{id}', 'DELETE', static fn (Request $request, string $server, int $id) => (new MinecraftModpackController())->remove($request, $server, $id), 20);

    $versions = static fn (string $action): callable => static fn (Request $request, string $server) => (new MinecraftVersionController())->{$action}($request, $server);
    $register('minecraft-versions-overview', 'minecraft-versions', 'GET', $versions('overview'), 60);
    $register('minecraft-versions-list', 'minecraft-versions/list', 'GET', $versions('versions'), 60);
    $register('minecraft-versions-install', 'minecraft-versions/install', 'POST', $versions('install'), 10);
    $register('minecraft-versions-jar', 'minecraft-versions/jar', 'POST', $versions('useJar'), 10);

    $players = static fn (string $action): callable => static fn (Request $request, string $server) => (new MinecraftPlayerController())->{$action}($request, $server);
    $register('minecraft-players-list', 'minecraft-players', 'GET', $players('players'), 60);
    $register('minecraft-players-details', 'minecraft-players/details', 'GET', $players('details'), 60);
    $register('minecraft-players-action', 'minecraft-players/action', 'POST', $players('action'), 60);

    $utils = static fn (string $action): callable => static fn (Request $request, string $server) => (new MinecraftUtilsController())->{$action}($request, $server);
    $register('minecraft-utils-overview', 'minecraft-utils', 'GET', $utils('overview'), 60);
    $register('minecraft-utils-motd', 'minecraft-utils/motd', 'POST', $utils('saveMotd'), 20);
    $register('minecraft-utils-world', 'minecraft-utils/world', 'POST', $utils('saveWorld'), 20);
    $register('minecraft-utils-placeholders', 'minecraft-utils/placeholders', 'GET', $utils('placeholders'), 30);
    $register('minecraft-utils-vote', 'minecraft-utils/vote', 'POST', $utils('vote'), 10);
};
