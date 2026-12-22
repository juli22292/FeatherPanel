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

use App\App;
use App\Chat\Spell;
use App\Chat\Server;
use App\Chat\ServerActivity;
use App\Helpers\ApiResponse;
use App\Services\Wings\Wings;
use App\Chat\MinecraftInstall;
use App\Services\MinecraftTools\InstallRunner;
use App\Services\MinecraftTools\MinecraftTools;
use App\Services\MinecraftTools\VersionCatalog;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Shared checks of the built-in Minecraft tools: the server always comes from the route. */
trait MinecraftToolAccessTrait
{
    use CheckSubuserPermissionsTrait;
    use GuardsUserIgnoredFiles;

    /** Root folders that are never worlds, so they are not opened one by one. */
    private const NOT_WORLDS = ['plugins', 'mods', 'logs', 'cache', 'config', 'libraries', 'versions', 'crash-reports', 'resourcepacks', 'debug'];

    /** The server when the tool is on for it and the user has every permission, else the error response. */
    private function toolServer(Request $request, string $uuidShort, string $tool, string ...$permissions): array | Response
    {
        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        $denied = $this->checkAllPermissions($request, $server, $permissions);
        if ($denied !== null) {
            return $denied;
        }
        $loader = MinecraftInstall::installedLoaders([(int) $server['id']])[(int) $server['id']] ?? null;
        if (!MinecraftTools::availability(Spell::getSpellById((int) $server['spell_id']), MinecraftTools::settings(), $loader)[$tool]) {
            return ApiResponse::error('This tool is not available for this server', 'MINECRAFT_TOOL_DISABLED', 403);
        }

        return $server;
    }

    private function wings(array $server, int $timeout = 30): Wings
    {
        return InstallRunner::connect($server, $timeout);
    }

    /** Entries of a directory, or null when it does not exist or cannot be read. */
    private function directory(Wings $wings, Request $request, array $server, string $path): ?array
    {
        $response = $wings->getServer()->listDirectory($server['uuid'], $path);
        if (!$response->isSuccessful()) {
            return null;
        }
        $data = $response->getData();
        // The daemons wrap their lists differently.
        $entries = is_array($data) ? ($data['contents'] ?? $data['entries'] ?? $data['files'] ?? $data) : [];

        return $this->filterIgnoredEntries($request, $server, $path, array_values(array_filter($entries, 'is_array')));
    }

    /** @return list<array{name: string}> directories with a level.dat, "world" first */
    private function worlds(Wings $wings, Request $request, array $server): array
    {
        $root = $this->directory($wings, $request, $server, '/');
        if ($root === null) {
            throw new \RuntimeException('Could not list the server root');
        }
        $worlds = [];
        foreach ($root as $entry) {
            $name = MinecraftTools::worldName($entry['name'] ?? null);
            if ($name === null || ($entry['directory'] ?? false) !== true || $name[0] === '.' || in_array(strtolower($name), self::NOT_WORLDS, true)) {
                continue;
            }
            if (in_array('level.dat', array_column($this->directory($wings, $request, $server, '/' . $name) ?? [], 'name'), true)) {
                $worlds[] = ['name' => $name];
            }
        }
        usort($worlds, static fn (array $a, array $b): int => [$a['name'] !== 'world', $a['name']] <=> [$b['name'] !== 'world', $b['name']]);

        return $worlds;
    }

    /** Contents of a small text file, or null when it does not exist, is too big or hidden from the user. */
    private function readText(Wings $wings, Request $request, array $server, string $path): ?string
    {
        if ($this->userIgnoredFiles($request, $server)->matches($path)) {
            return null;
        }
        $response = $wings->getServer()->getFileContentsRaw($server['uuid'], $path);

        return $response->isSuccessful() ? $response->getRawBody() : null;
    }

    /** @return array<string, string> server.properties as key => value */
    private function serverProperties(Wings $wings, Request $request, array $server): array
    {
        $values = [];
        foreach (preg_split('/\R/', (string) $this->readText($wings, $request, $server, '/server.properties')) ?: [] as $line) {
            if ($line !== '' && $line[0] !== '#' && str_contains($line, '=')) {
                [$key, $value] = explode('=', $line, 2);
                $values[trim($key)] = MinecraftTools::propertyValue(trim($value));
            }
        }

        return $values;
    }

    /**
     * Server software and Minecraft version: what the tools installed last, else what the files tell.
     *
     * @return array{software: ?string, minecraft: ?string}
     */
    private function software(Wings $wings, Request $request, array $server): array
    {
        $installed = MinecraftInstall::latestInstalled((int) $server['id']);
        if ($installed !== null && $installed['source'] !== 'custom') {
            return ['software' => $installed['loader'] ?: $installed['source'], 'minecraft' => $installed['minecraft_version'] ?: null];
        }
        $names = fn (string $path): array => array_column($this->directory($wings, $request, $server, $path) ?? [], 'name');
        $root = array_flip($names('/'));
        $libraries = isset($root['libraries']) ? array_flip($names('/libraries/net')) : [];
        if (isset($libraries['neoforged'])) {
            $builds = $names('/libraries/net/neoforged/neoforge') ?: $names('/libraries/net/neoforged/forge');
            $versions = array_filter(array_map(VersionCatalog::neoForgeMinecraft(...), $builds));
            usort($versions, version_compare(...));

            return ['software' => 'neoforge', 'minecraft' => array_pop($versions)];
        }
        if (isset($libraries['minecraftforge']) && !isset($root['fabric-server-launcher.properties'])) {
            $versions = array_map(static fn (string $name): string => explode('-', $name)[0], $names('/libraries/net/minecraftforge/forge'));
            usort($versions, version_compare(...));

            return ['software' => 'forge', 'minecraft' => array_pop($versions)];
        }
        $software = match (true) {
            isset($root['quilt-server-launcher.properties']) => 'quilt',
            isset($root['.fabric']), isset($root['fabric-server-launcher.properties']) => 'fabric',
            isset($root['velocity.toml']) => 'velocity',
            isset($root['purpur.yml']) => 'purpur',
            isset($root['version_history.json']), isset($root['paper.yml']) => 'paper',
            isset($root['spigot.yml']) => 'spigot',
            isset($root['server.properties']) => 'vanilla',
            default => null,
        };
        $versions = preg_grep('/^\d+(\.\d+)+$/', isset($root['versions']) ? $names('/versions') : []) ?: [];
        if ($versions === [] && $software === 'fabric' && isset($root['.fabric'])) {
            $versions = preg_filter('/^.*?-?(\d+\.\d+(?:\.\d+)?)-.*$/', '$1', $names('/.fabric/server')) ?: [];
        }
        usort($versions, version_compare(...));

        return ['software' => $software, 'minecraft' => array_pop($versions)];
    }

    private function record(Request $request, array $server, string $event, array $metadata): void
    {
        $user = $request->attributes->get('user');
        ServerActivity::createActivity([
            'server_id' => $server['id'],
            'node_id' => $server['node_id'],
            'user_id' => $user['id'] ?? null,
            'ip' => $user['last_ip'] ?? null,
            'event' => $event,
            'metadata' => json_encode($metadata),
        ]);
    }

    private static function text(Request $request, string $key, int $max): string
    {
        return self::field($request->query->all(), $key, $max);
    }

    private static function field(mixed $source, string $key, int $max): string
    {
        $value = is_array($source) ? ($source[$key] ?? '') : '';

        return is_string($value) ? mb_substr(trim($value), 0, $max) : '';
    }

    private function failed(\Throwable $e, string $message, string $code, int $status = 502): Response
    {
        App::getInstance(true)->getLogger()->error($message . ': ' . $e->getMessage() . ($e->getPrevious() !== null ? ' (' . $e->getPrevious()->getMessage() . ')' : ''));

        return ApiResponse::error($message, $code, $status);
    }
}
