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
use App\Cache\Cache;
use App\SubuserPermissions;
use App\Helpers\ApiResponse;
use App\Chat\MinecraftInstalledPlugin;
use App\Services\Wings\Wings;
use App\Services\MinecraftTools\MinecraftTools;
use App\Services\MinecraftTools\PluginIdentifier;
use App\Services\MinecraftTools\Providers\PluginProvider;
use App\Services\MinecraftTools\Providers\ProviderException;
use App\Services\MinecraftTools\Providers\AbstractPluginService;
use App\Services\MinecraftTools\Providers\HangarPluginService;
use App\Services\MinecraftTools\Providers\ModrinthPluginService;
use App\Services\MinecraftTools\Providers\PolymartPluginService;
use App\Services\MinecraftTools\Providers\SpigotMCPluginService;
use App\Services\MinecraftTools\Providers\CurseForgePluginService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Built-in Minecraft Plugin Manager: search plugin sites and install into /plugins. */
class MinecraftPluginController
{
    use MinecraftToolAccessTrait;

    private const PAGE_SIZE = 24;
    private const DIRECTORY = '/plugins';
    /** Larger files are listed, but not read from the node to identify them. */
    private const MAX_CHECK_SIZE = 50 * 1024 * 1024;

    /** Providers and Minecraft versions for the filters. */
    public function options(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, MinecraftTools::PLUGINS, SubuserPermissions::FILE_READ);
        if ($server instanceof Response) {
            return $server;
        }

        return ApiResponse::success([
            'providers' => MinecraftTools::usableProviders(MinecraftTools::settings()),
            // Cached for a day; falls back to a built-in list when Modrinth is down.
            'minecraft_versions' => array_column((new ModrinthPluginService())->getMinecraftVersions(), 'version'),
        ]);
    }

    public function search(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, MinecraftTools::PLUGINS, SubuserPermissions::FILE_READ);
        if ($server instanceof Response) {
            return $server;
        }
        $provider = self::text($request, 'provider', 20);
        if (!self::usable($provider)) {
            return self::unknownProvider();
        }
        $query = self::text($request, 'query', 100);
        $loader = self::text($request, 'loader', 30);
        $version = self::text($request, 'minecraft_version', 30);
        $page = min(max($request->query->getInt('page', 1), 1), 400);

        try {
            $result = $this->cached('search', [$provider, $query, $loader, $version, $page], 5, fn (): array => $this->service($provider)->search([
                'searchQuery' => $query,
                'pageSize' => self::PAGE_SIZE,
                'page' => $page,
                'minecraftVersion' => $version ?: null,
                'pluginLoader' => $loader ?: null,
            ]));
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not load plugins from this source', 'PLUGIN_SEARCH_FAILED');
        }

        return ApiResponse::success([
            'plugins' => $result['data'],
            'pagination' => [
                'current_page' => $page,
                'per_page' => self::PAGE_SIZE,
                'total' => (int) $result['total'],
                'total_pages' => max(1, (int) ceil($result['total'] / self::PAGE_SIZE)),
            ],
        ]);
    }

    public function versions(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, MinecraftTools::PLUGINS, SubuserPermissions::FILE_READ);
        if ($server instanceof Response) {
            return $server;
        }
        $provider = self::text($request, 'provider', 20);
        $pluginId = self::text($request, 'plugin_id', 255);
        if (!self::usable($provider)) {
            return self::unknownProvider();
        }
        if ($pluginId === '') {
            return ApiResponse::error('Select a plugin', 'PLUGIN_ID_REQUIRED', 400);
        }

        try {
            return ApiResponse::success(['versions' => $this->pluginVersions(
                $provider,
                $pluginId,
                self::text($request, 'loader', 30) ?: null,
                self::text($request, 'minecraft_version', 30) ?: null,
            )]);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not load the versions of this plugin', 'PLUGIN_VERSIONS_FAILED');
        }
    }

    public function installed(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, MinecraftTools::PLUGINS, SubuserPermissions::FILE_READ);
        if ($server instanceof Response) {
            return $server;
        }

        try {
            $jars = $this->jars($this->wings($server), $request, $server);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not read the plugins folder', 'PLUGIN_LIST_FAILED');
        }
        $records = self::records($server);

        return ApiResponse::success(['plugins' => array_map(
            fn (array $jar): array => $this->installedEntry($server, $jar, $records[$jar['name']] ?? null, false),
            array_values($jars),
        )]);
    }

    /**
     * Look up one installed file: what it is, where it is published and whether there is an update.
     * The list itself does not wait for this, because every file has to be read from the node once.
     */
    public function check(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, MinecraftTools::PLUGINS, SubuserPermissions::FILE_READ, SubuserPermissions::FILE_READ_CONTENT);
        if ($server instanceof Response) {
            return $server;
        }
        $file = self::field(json_decode($request->getContent(), true), 'file', 255);

        try {
            $wings = $this->wings($server, 60);
            $jar = $this->jars($wings, $request, $server)[$file] ?? null;
            if ($jar === null) {
                return self::notInstalled();
            }
            $record = self::records($server)[$file] ?? null;
            if ($record === null && $jar['size'] <= self::MAX_CHECK_SIZE && !is_array(Cache::get(self::identityKey($server, $jar)))) {
                $content = $wings->getServer()->getFileContentsRaw($server['uuid'], self::DIRECTORY . '/' . $file, true);
                if (!$content->isSuccessful()) {
                    throw new \RuntimeException($content->getError());
                }
                $identity = PluginIdentifier::identify($content->getRawBody());
                if ($identity['status'] === PluginIdentifier::MANAGED) {
                    // From now on it is updated like a plugin installed here.
                    $record = $this->adopt($server, $file, $identity);
                }
                // A missing answer is asked for again soon, a private plugin may be published later.
                Cache::put(self::identityKey($server, $jar), $identity, $identity['status'] === PluginIdentifier::UNKNOWN ? 10 : 1440);
            }
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not check this plugin', 'PLUGIN_CHECK_FAILED');
        }

        return ApiResponse::success(['plugin' => $this->installedEntry($server, $jar, $record, true)]);
    }

    public function install(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, MinecraftTools::PLUGINS, SubuserPermissions::FILE_CREATE);
        if ($server instanceof Response) {
            return $server;
        }
        $body = json_decode($request->getContent(), true);
        $provider = self::field($body, 'provider', 20);
        $pluginId = self::field($body, 'plugin_id', 255);
        $versionId = self::field($body, 'version_id', 255);
        if (!self::usable($provider)) {
            return self::unknownProvider();
        }
        if ($pluginId === '' || $versionId === '') {
            return ApiResponse::error('Select a plugin and a version', 'PLUGIN_VERSION_REQUIRED', 400);
        }
        foreach (MinecraftInstalledPlugin::getByServerUuid($server['uuidShort']) as $record) {
            if ($record['provider'] === $provider && $record['plugin_id'] === $pluginId) {
                // Installing another version of the same plugin replaces it instead of leaving two jars.
                if ($denied = $this->checkPermission($request, $server, SubuserPermissions::FILE_DELETE)) {
                    return $denied;
                }

                return $this->download($request, $server, $provider, $pluginId, $versionId, $record);
            }
        }

        return $this->download($request, $server, $provider, $pluginId, $versionId, null);
    }

    public function update(Request $request, string $uuidShort, int $id): Response
    {
        $server = $this->toolServer($request, $uuidShort, MinecraftTools::PLUGINS, SubuserPermissions::FILE_CREATE, SubuserPermissions::FILE_DELETE);
        if ($server instanceof Response) {
            return $server;
        }
        $record = self::ownRecord($server, $id);
        if ($record === null) {
            return self::notInstalled();
        }
        $versionId = self::field(json_decode($request->getContent(), true), 'version_id', 255);
        if ($versionId === '') {
            return ApiResponse::error('Select a plugin and a version', 'PLUGIN_VERSION_REQUIRED', 400);
        }
        if (!self::usable($record['provider'])) {
            return self::unknownProvider();
        }

        return $this->download($request, $server, $record['provider'], $record['plugin_id'], $versionId, $record);
    }

    public function delete(Request $request, string $uuidShort, int $id): Response
    {
        $server = $this->toolServer($request, $uuidShort, MinecraftTools::PLUGINS, SubuserPermissions::FILE_DELETE);
        if ($server instanceof Response) {
            return $server;
        }
        $record = self::ownRecord($server, $id);
        if ($record === null) {
            return self::notInstalled();
        }
        $file = basename((string) $record['file_path']);
        if ($this->userIgnoredFiles($request, $server)->matches(self::DIRECTORY . '/' . $file)) {
            return $this->ignoredFilesDenied();
        }

        try {
            $response = $this->wings($server)->getServer()->deleteFiles($server['uuid'], self::DIRECTORY, [$file]);
            if (!$response->isSuccessful()) {
                throw new \RuntimeException($response->getError());
            }
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not delete the plugin file', 'PLUGIN_DELETE_FAILED');
        }
        MinecraftInstalledPlugin::delete($id);
        $this->record($request, $server, 'minecraft_plugin_deleted', ['file' => $file]);

        return ApiResponse::success(['file' => $file]);
    }

    /** Pull a version onto the server. The old file goes only after the new one has arrived. */
    private function download(Request $request, array $server, string $provider, string $pluginId, string $versionId, ?array $old): Response
    {
        try {
            $details = $this->service($provider)->getDownloadDetails($pluginId, $versionId);
            $url = (string) $details['downloadUrl'];
            if (preg_match('#^https?://#i', $url) !== 1) {
                return ApiResponse::error('This plugin can only be downloaded from its website', 'PLUGIN_NO_DOWNLOAD', 422);
            }
            $file = MinecraftTools::jarFileName($details['fileName'] ?? basename((string) parse_url($url, PHP_URL_PATH)), $pluginId);
            $oldFile = $old !== null ? basename((string) $old['file_path']) : null;
            $ignored = $this->userIgnoredFiles($request, $server);
            foreach (array_filter([$file, $oldFile]) as $name) {
                if ($ignored->matches(self::DIRECTORY . '/' . $name)) {
                    return $this->ignoredFilesDenied();
                }
            }

            $files = $this->wings($server, 120)->getServer();
            // Pulling into a missing folder fails on some daemons; an existing one is left alone.
            $files->createDirectory($server['uuid'], 'plugins', '/');
            $pulled = $files->pullFile($server['uuid'], $url, self::DIRECTORY, $file, true, false);
            if (!$pulled->isSuccessful()) {
                throw new \RuntimeException($pulled->getError());
            }
            if ($oldFile !== null && $oldFile !== $file) {
                $removed = $files->deleteFiles($server['uuid'], self::DIRECTORY, [$oldFile]);
                if (!$removed->isSuccessful()) {
                    App::getInstance(true)->getLogger()->warning('Could not delete the old plugin file ' . $oldFile . ': ' . $removed->getError());
                }
            }
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not download the plugin to the server', 'PLUGIN_INSTALL_FAILED');
        }

        $versionName = $this->versionName($provider, $pluginId, $versionId);
        $path = self::DIRECTORY . '/' . $file;
        if ($old !== null) {
            MinecraftInstalledPlugin::update((int) $old['id'], $versionId, $versionName, $file, $path);
        } else {
            MinecraftInstalledPlugin::create($server['uuidShort'], $provider, $pluginId, $versionId, $file, $versionName, $path);
        }
        $this->record($request, $server, $old !== null ? 'minecraft_plugin_updated' : 'minecraft_plugin_installed', [
            'file' => $file,
            'provider' => $provider,
            'version' => $versionName,
        ]);

        return ApiResponse::success(['file' => $file, 'version_name' => $versionName]);
    }

    private function versionName(string $provider, string $pluginId, string $versionId): string
    {
        try {
            foreach ($this->pluginVersions($provider, $pluginId) as $version) {
                if ($version['id'] === $versionId) {
                    return mb_substr((string) $version['name'], 0, 255);
                }
            }
        } catch (\Throwable) {
            // The plugin is installed either way; the ID is good enough as a label.
        }

        return $versionId;
    }

    /** @return array<string, array{name: string, size: int, modified: string}> jar files in /plugins by name */
    private function jars(Wings $wings, Request $request, array $server): array
    {
        $entries = $this->directory($wings, $request, $server, self::DIRECTORY);
        if ($entries === null) {
            // No folder yet is fine; a node that does not answer is not "no plugins".
            $root = $this->directory($wings, $request, $server, '/');
            if ($root === null || in_array('plugins', array_column($root, 'name'), true)) {
                throw new \RuntimeException('The node did not list the plugins folder');
            }
            $entries = [];
        }
        $jars = [];
        foreach ($entries as $entry) {
            $name = (string) ($entry['name'] ?? '');
            if (str_ends_with(strtolower($name), '.jar') && ($entry['directory'] ?? false) !== true) {
                $jars[$name] = [
                    'name' => $name,
                    'size' => (int) ($entry['size'] ?? 0),
                    'modified' => (string) ($entry['modified'] ?? $entry['modified_at'] ?? ''),
                ];
            }
        }
        uksort($jars, 'strcasecmp');

        return $jars;
    }

    /** @return array<string, array> newest record of every file */
    private static function records(array $server): array
    {
        $records = [];
        foreach (MinecraftInstalledPlugin::getByServerUuid($server['uuidShort']) as $record) {
            $records[basename((string) $record['file_path'])] ??= $record;
        }

        return $records;
    }

    /** One row of the installed list. Without $lookup only what is already known, "checked" tells if that is all. */
    private function installedEntry(array $server, array $jar, ?array $record, bool $lookup): array
    {
        $identity = Cache::get(self::identityKey($server, $jar));
        $identity = is_array($identity) ? $identity : null;
        $entry = [
            'id' => null,
            'file' => $jar['name'],
            'name' => $identity['name'] ?? null,
            'status' => $identity['status'] ?? ($lookup ? PluginIdentifier::UNKNOWN : null),
            'provider' => $identity['provider'] ?? null,
            'version_name' => $identity['version_name'] ?? null,
            'url' => $identity['url'] ?? null,
            'update' => null,
            'checked' => $lookup || $identity !== null || $jar['size'] > self::MAX_CHECK_SIZE,
        ];
        if ($record === null) {
            if ($entry['status'] === null && $entry['checked']) {
                $entry['status'] = PluginIdentifier::UNKNOWN;
            }
            if ($entry['status'] === PluginIdentifier::MANAGED) {
                // Its source is turned off here, so it is known but not updated.
                $entry['status'] = PluginIdentifier::LISTED;
            }

            return $entry;
        }

        $entry = [
            ...$entry,
            'id' => (int) $record['id'],
            'status' => PluginIdentifier::MANAGED,
            'provider' => $record['provider'],
            'version_name' => $record['version_name'],
            'checked' => true,
        ];
        if (in_array($record['provider'], MinecraftTools::usableProviders(MinecraftTools::settings()), true)) {
            if ($lookup || is_array(Cache::get(self::versionsKey($record['provider'], $record['plugin_id'])))) {
                $entry['update'] = $this->newerVersion($record);
            } else {
                $entry['checked'] = false;
            }
        }

        return $entry;
    }

    private static function identityKey(array $server, array $jar): string
    {
        return 'mctools:jar:' . hash('sha256', json_encode([$server['uuid'], $jar['name'], $jar['size'], $jar['modified']]));
    }

    /** Remember a file that was put on the server by hand as this published version. */
    private function adopt(array $server, string $file, array $identity): ?array
    {
        if (!self::usable($identity['provider'])) {
            return null;
        }
        $id = MinecraftInstalledPlugin::create(
            $server['uuidShort'],
            $identity['provider'],
            $identity['plugin_id'],
            $identity['version_id'],
            $file,
            mb_substr($identity['version_name'], 0, 255),
            self::DIRECTORY . '/' . $file,
        );

        return $id === null ? null : MinecraftInstalledPlugin::getById($id);
    }

    private function newerVersion(array $record): ?array
    {
        try {
            $versions = $this->pluginVersions($record['provider'], $record['plugin_id']);
        } catch (\Throwable) {
            return null;
        }

        return self::pickUpdate($versions, $record['provider'], $record['version_id']);
    }

    /**
     * Newest version that fits the installed one. Sites list newest first and mix builds for
     * different server software and Minecraft versions.
     */
    public static function pickUpdate(array $versions, string $provider, string $installedId): ?array
    {
        if ($provider === PluginProvider::Hangar->value) {
            // Hangar IDs are PLATFORM-version: a Velocity build is no update for a Paper one.
            $platform = explode('-', $installedId, 2)[0] . '-';
            $versions = array_values(array_filter($versions, static fn (array $v): bool => str_starts_with($v['id'], $platform)));
        }
        $position = array_search($installedId, array_column($versions, 'id'), true);
        if ($position === false) {
            // Modrinth lists every version: an unknown one was removed there, and nothing tells what fits.
            $latest = $provider === PluginProvider::Modrinth->value ? null : ($versions[0] ?? null);

            return $latest === null ? null : ['version_id' => $latest['id'], 'version_name' => $latest['name']];
        }
        $installed = $versions[$position];
        $fits = static fn (array $version, string $key): bool => empty($installed[$key]) || empty($version[$key]) || array_intersect($installed[$key], $version[$key]) !== [];
        foreach (array_slice($versions, 0, $position) as $version) {
            if ($fits($version, 'loaders') && $fits($version, 'game_versions') && (($version['stable'] ?? true) || !($installed['stable'] ?? true))) {
                return ['version_id' => $version['id'], 'version_name' => $version['name']];
            }
        }

        return null;
    }

    private function pluginVersions(string $provider, string $pluginId, ?string $loader = null, ?string $minecraftVersion = null): array
    {
        return $this->cached('versions', [$provider, $pluginId, $loader, $minecraftVersion], 15, fn (): array => array_map(
            static fn (array $version): array => [
                'id' => (string) $version['id'],
                'name' => (string) $version['name'],
                'game_versions' => $version['game_versions'] ?? [],
                'loaders' => $version['loaders'] ?? [],
                'stable' => $version['stable'] ?? true,
            ],
            $this->service($provider)->versions($pluginId, $loader, $minecraftVersion),
        ));
    }

    private static function versionsKey(string $provider, string $pluginId): string
    {
        return self::cacheKey('versions', [$provider, $pluginId, null, null]);
    }

    private static function cacheKey(string $kind, array $key): string
    {
        return 'mctools:' . $kind . ':' . hash('sha256', json_encode($key));
    }

    /** @param callable(): array $load */
    private function cached(string $kind, array $key, int $minutes, callable $load): array
    {
        $cacheKey = self::cacheKey($kind, $key);
        $value = Cache::get($cacheKey);
        if (!is_array($value)) {
            $value = $load();
            Cache::put($cacheKey, $value, $minutes);
        }

        return $value;
    }

    private function service(string $provider): AbstractPluginService
    {
        return match (PluginProvider::tryFrom($provider)) {
            PluginProvider::Modrinth => new ModrinthPluginService(),
            PluginProvider::SpigotMC => new SpigotMCPluginService(),
            PluginProvider::CurseForge => new CurseForgePluginService(),
            PluginProvider::Hangar => new HangarPluginService(),
            PluginProvider::Polymart => new PolymartPluginService(),
            null => throw new ProviderException('Unknown plugin source'),
        };
    }

    private static function usable(string $provider): bool
    {
        return in_array($provider, MinecraftTools::usableProviders(MinecraftTools::settings()), true);
    }

    private static function ownRecord(array $server, int $id): ?array
    {
        $record = MinecraftInstalledPlugin::getById($id);

        return $record !== null && $record['server_uuid'] === $server['uuidShort'] ? $record : null;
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

    private static function unknownProvider(): Response
    {
        return ApiResponse::error('This plugin source is not available', 'PLUGIN_SOURCE_UNAVAILABLE', 400);
    }

    private static function notInstalled(): Response
    {
        return ApiResponse::error('This plugin is not installed on the server', 'MINECRAFT_PLUGIN_NOT_FOUND', 404);
    }
}
