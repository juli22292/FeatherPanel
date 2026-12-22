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
use App\Services\MinecraftTools\MinecraftTools;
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
            $entries = $this->directory($this->wings($server), $request, $server, self::DIRECTORY) ?? [];
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not read the plugins folder', 'PLUGIN_LIST_FAILED');
        }
        $jars = [];
        foreach ($entries as $entry) {
            $name = (string) ($entry['name'] ?? '');
            if (str_ends_with(strtolower($name), '.jar')) {
                $jars[$name] = true;
            }
        }

        $plugins = [];
        $providers = MinecraftTools::usableProviders(MinecraftTools::settings());
        foreach (MinecraftInstalledPlugin::getByServerUuid($server['uuidShort']) as $record) {
            $file = basename((string) $record['file_path']);
            // Deleted by hand, or an older record of the same file.
            if (!isset($jars[$file])) {
                continue;
            }
            unset($jars[$file]);
            $plugins[] = [
                'id' => (int) $record['id'],
                'provider' => $record['provider'],
                'file' => $file,
                'version_name' => $record['version_name'],
                'installed_at' => $record['installed_at'],
                'update' => in_array($record['provider'], $providers, true) ? $this->newerVersion($record) : null,
            ];
        }

        return ApiResponse::success(['plugins' => $plugins, 'other_files' => array_keys($jars)]);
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

    private function newerVersion(array $record): ?array
    {
        try {
            $versions = $this->pluginVersions($record['provider'], $record['plugin_id']);
        } catch (\Throwable) {
            return null;
        }
        if ($record['provider'] === PluginProvider::Hangar->value) {
            // Hangar IDs are PLATFORM-version: a Velocity build is no update for a Paper one.
            $platform = explode('-', $record['version_id'], 2)[0] . '-';
            $versions = array_values(array_filter($versions, static fn (array $v): bool => str_starts_with($v['id'], $platform)));
        }
        $latest = $versions[0] ?? null;

        return $latest !== null && $latest['id'] !== $record['version_id']
            ? ['version_id' => $latest['id'], 'version_name' => $latest['name']]
            : null;
    }

    private function pluginVersions(string $provider, string $pluginId, ?string $loader = null, ?string $minecraftVersion = null): array
    {
        return $this->cached('versions', [$provider, $pluginId, $loader, $minecraftVersion], 15, fn (): array => array_map(
            static fn (array $version): array => [
                'id' => (string) $version['id'],
                'name' => (string) $version['name'],
                'game_versions' => $version['game_versions'] ?? [],
            ],
            $this->service($provider)->versions($pluginId, $loader, $minecraftVersion),
        ));
    }

    /** @param callable(): array $load */
    private function cached(string $kind, array $key, int $minutes, callable $load): array
    {
        $cacheKey = 'mctools:' . $kind . ':' . hash('sha256', json_encode($key));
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
