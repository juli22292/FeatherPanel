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

use App\Cache\Cache;
use GuzzleHttp\Client;
use App\SubuserPermissions;
use App\Helpers\ApiResponse;
use App\Services\Wings\Wings;
use App\Services\MinecraftTools\MinecraftTools;
use App\Services\MinecraftTools\VanillaTweaksVersion;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Built-in datapack installer: builds Vanilla Tweaks packs and writes them into a world. */
class MinecraftDatapackController
{
    use MinecraftToolAccessTrait;

    private const HOST = 'https://vanillatweaks.net';
    private const TYPES = ['datapacks' => 'dp', 'craftingtweaks' => 'ct', 'resourcepacks' => 'rp'];
    private const MAX_PACKS = 300;

    /** Root folders that are never worlds, so they are not opened one by one. */
    private const NOT_WORLDS = ['plugins', 'mods', 'logs', 'cache', 'config', 'libraries', 'versions', 'crash-reports', 'resourcepacks', 'debug'];

    private Client $http;

    public function __construct()
    {
        $this->http = new Client([
            'base_uri' => self::HOST,
            'timeout' => 30,
            'connect_timeout' => 10,
        ]);
    }

    /** Worlds, supported Minecraft versions and the version found on the server. */
    public function options(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, MinecraftTools::DATAPACKS, SubuserPermissions::FILE_READ);
        if ($server instanceof Response) {
            return $server;
        }

        try {
            $wings = $this->wings($server);
            $worlds = $this->worlds($wings, $request, $server);
            $folders = array_column(array_filter(
                $this->directory($wings, $request, $server, '/versions') ?? [],
                static fn (array $entry): bool => ($entry['directory'] ?? false) === true,
            ), 'name');
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not read the server files', 'DATAPACK_WORLDS_FAILED');
        }

        $versions = VanillaTweaksVersion::getAvailableVersions($this->http);
        if ($versions === []) {
            return ApiResponse::error('Vanilla Tweaks is not reachable right now', 'VANILLA_TWEAKS_UNAVAILABLE', 502);
        }
        $detected = VanillaTweaksVersion::pickNewest($folders);

        return ApiResponse::success([
            'worlds' => $worlds,
            'versions' => $versions,
            'version' => in_array($detected, $versions, true) ? $detected : $versions[0],
            'detected' => $detected,
        ]);
    }

    public function packs(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, MinecraftTools::DATAPACKS, SubuserPermissions::FILE_READ);
        if ($server instanceof Response) {
            return $server;
        }
        [$type, $version] = $this->selection($request->query->all());
        if ($type === null || $version === null) {
            return self::invalidSelection();
        }

        $cacheKey = 'mctools:packs:' . $version . ':' . $type;
        $data = Cache::get($cacheKey);
        if (!is_array($data)) {
            try {
                $body = (string) $this->http->get('/assets/resources/json/' . $version . '/' . self::TYPES[$type] . 'categories.json', [
                    'headers' => $this->headers($request, $type),
                ])->getBody();
                $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($data) || !is_array($data['categories'] ?? null)) {
                    throw new \RuntimeException('Unexpected answer');
                }
            } catch (\Throwable $e) {
                return $this->failed($e, 'Vanilla Tweaks is not reachable right now', 'VANILLA_TWEAKS_UNAVAILABLE');
            }
            Cache::put($cacheKey, $data, 60);
        }

        return ApiResponse::success(['categories' => $data['categories']]);
    }

    /** Pack icon, proxied so the browser of the user never contacts Vanilla Tweaks. */
    public function image(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, MinecraftTools::DATAPACKS, SubuserPermissions::FILE_READ);
        if ($server instanceof Response) {
            return $server;
        }
        [$type, $version] = $this->selection($request->query->all());
        $pack = $request->query->all()['pack'] ?? null;
        if ($type === null || $version === null || !is_string($pack) || preg_match('/^[^\/\\\\\x00-\x1f]{1,120}$/', $pack) !== 1 || trim($pack, '.') === '') {
            return self::invalidSelection();
        }

        $path = '/assets/resources/icons/' . $type . '/' . $version . '/' . rawurlencode($pack) . '.png';
        $cacheKey = 'mctools:icon:' . hash('sha256', $path);
        $image = Cache::get($cacheKey);
        if (!is_string($image)) {
            try {
                $response = $this->http->get($path, ['headers' => $this->headers($request, $type), 'http_errors' => false, 'timeout' => 10]);
                $body = (string) $response->getBody();
                $isPng = $response->getStatusCode() === 200 && str_starts_with($body, "\x89PNG");
                // Remember missing icons too. Base64, because cache files hold JSON.
                $image = $isPng && strlen($body) < 1048576 ? base64_encode($body) : '';
                Cache::put($cacheKey, $image, 1440);
            } catch (\Throwable) {
                $image = '';
            }
        }
        if ($image === '') {
            return new Response('', 404, ['Cache-Control' => 'private, max-age=3600']);
        }

        return new Response((string) base64_decode($image), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function install(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, MinecraftTools::DATAPACKS, SubuserPermissions::FILE_CREATE);
        if ($server instanceof Response) {
            return $server;
        }
        $body = json_decode($request->getContent(), true);
        [$type, $version] = $this->selection(is_array($body) ? $body : []);
        $packs = self::packSelection(is_array($body) ? ($body['packs'] ?? null) : null);
        if ($type === null || $version === null || $packs === null) {
            return self::invalidSelection();
        }
        $world = null;
        if ($type !== 'resourcepacks') {
            $world = MinecraftTools::worldName($body['world'] ?? null);
            if ($world === null) {
                return ApiResponse::error('Select a world', 'DATAPACK_WORLD_REQUIRED', 400);
            }
        }
        // Resource packs belong to the game client: they are only put on the server to download from there.
        $directory = $world === null ? '/resourcepacks' : '/' . $world . '/datapacks';
        if ($this->userIgnoredFiles($request, $server)->matches($directory)) {
            return $this->ignoredFilesDenied();
        }

        try {
            $files = $this->buildPack($request, $type, $version, $packs);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Vanilla Tweaks could not build these packs', 'DATAPACK_BUILD_FAILED');
        }

        try {
            $wings = $this->wings($server, 60);
            if ($world !== null && !in_array($world, array_column($this->worlds($wings, $request, $server), 'name'), true)) {
                return ApiResponse::error('Select a world', 'DATAPACK_WORLD_REQUIRED', 400);
            }
            $wings->getServer()->createDirectory($server['uuid'], basename($directory), dirname($directory));
            foreach ($files as $name => $content) {
                $written = $wings->getServer()->writeFile($server['uuid'], $directory . '/' . $name, $content);
                if (!$written->isSuccessful()) {
                    throw new \RuntimeException($written->getError());
                }
            }
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not write the packs to the server', 'DATAPACK_INSTALL_FAILED');
        }

        $this->record($request, $server, 'minecraft_datapacks_installed', [
            'type' => $type,
            'world' => $world,
            'packs' => array_sum(array_map('count', $packs)),
        ]);

        return ApiResponse::success(['directory' => $directory, 'files' => array_keys($files)]);
    }

    /** @return array<string, string> file name => content */
    private function buildPack(Request $request, string $type, string $version, array $packs): array
    {
        $headers = $this->headers($request, $type);
        $result = json_decode((string) $this->http->post('/assets/server/zip' . $type . '.php', [
            'headers' => $headers,
            'form_params' => ['version' => $version, 'packs' => json_encode($packs)],
        ])->getBody(), true);
        $link = is_array($result) && ($result['status'] ?? '') === 'success' ? ($result['link'] ?? null) : null;
        if (!is_string($link) || preg_match('#^/[^/\\\\]#', $link) !== 1) {
            throw new \RuntimeException(is_array($result) && is_string($result['message'] ?? null) ? $result['message'] : 'No download link');
        }
        $archive = (string) $this->http->get($link, ['headers' => $headers])->getBody();
        if (!str_starts_with($archive, 'PK')) {
            throw new \RuntimeException('The download is not a zip file');
        }

        // Crafting tweaks and resource packs are one pack; datapacks come as a zip of zips.
        if ($type !== 'datapacks') {
            return [self::zipName(basename((string) parse_url($link, PHP_URL_PATH)), 'vanillatweaks-' . $type . '-' . $version) => $archive];
        }

        $temp = tempnam(sys_get_temp_dir(), 'vtpack');
        $zip = new \ZipArchive();
        $files = [];
        try {
            file_put_contents($temp, $archive);
            if ($zip->open($temp) !== true) {
                throw new \RuntimeException('The download could not be opened');
            }
            if ($zip->locateName('pack.mcmeta') !== false) {
                // Already a single datapack.
                $files[self::zipName(basename((string) parse_url($link, PHP_URL_PATH)), 'vanillatweaks-' . $version)] = $archive;
            }
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $name = (string) $zip->getNameIndex($i);
                if (str_ends_with(strtolower($name), '.zip')) {
                    $files[self::zipName(basename($name), 'datapack-' . $i)] = (string) $zip->getFromIndex($i);
                }
            }
            $zip->close();
        } finally {
            @unlink($temp);
        }
        if ($files === []) {
            throw new \RuntimeException('The download contains no datapacks');
        }

        return $files;
    }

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

    /** @return array{0: ?string, 1: ?string} type and Vanilla Tweaks version */
    private function selection(array $input): array
    {
        $type = $input['type'] ?? null;
        $version = $input['version'] ?? null;

        return [
            is_string($type) && isset(self::TYPES[$type]) ? $type : null,
            is_string($version) ? VanillaTweaksVersion::resolve($version, $this->http) : null,
        ];
    }

    /** {category: [pack, ...]} with the category names Vanilla Tweaks expects. */
    private static function packSelection(mixed $input): ?array
    {
        if (!is_array($input) || $input === []) {
            return null;
        }
        $count = 0;
        $packs = [];
        foreach ($input as $category => $names) {
            if (!is_array($names) || !array_is_list($names)) {
                return null;
            }
            foreach ($names as $name) {
                if (!is_string($name) || $name === '' || strlen($name) > 120 || ++$count > self::MAX_PACKS) {
                    return null;
                }
            }
            if ($names !== []) {
                $packs[strtolower(str_replace(['/', ' '], '-', (string) $category))] = $names;
            }
        }

        return $packs === [] ? null : $packs;
    }

    private static function zipName(string $name, string $fallback): string
    {
        $clean = trim((string) preg_replace('/[^A-Za-z0-9 ._+()\[\]-]+/', '-', $name), ' .-');

        return ($clean === '' || strtolower($clean) === 'zip' ? $fallback : (string) preg_replace('/\.zip$/i', '', $clean)) . '.zip';
    }

    /** Headers the pack picker of Vanilla Tweaks sends; the request is made for the user's browser. */
    private function headers(Request $request, string $type): array
    {
        return [
            'User-Agent' => (string) $request->headers->get('User-Agent', 'FeatherPanel'),
            'Referer' => self::HOST . '/picker/' . $type . '/',
            'X-Requested-With' => 'XMLHttpRequest',
        ];
    }

    private static function invalidSelection(): Response
    {
        return ApiResponse::error('Select a supported Minecraft version and at least one pack', 'DATAPACK_SELECTION_INVALID', 400);
    }
}
