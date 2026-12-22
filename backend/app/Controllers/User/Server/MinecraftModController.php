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
use App\Chat\MinecraftMod;
use App\SubuserPermissions;
use App\Helpers\ApiResponse;
use App\Services\Wings\Wings;
use App\Services\MinecraftTools\MinecraftTools;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\MinecraftTools\Content\ContentSource;
use App\Services\MinecraftTools\Content\ModrinthContent;
use App\Services\MinecraftTools\Content\CurseForgeContent;
use App\Services\MinecraftTools\Providers\ProviderException;
use App\Services\MinecraftTools\Providers\ModrinthPluginService;

/** Built-in Minecraft Mod Manager: search mods and install them with the mods they need into /mods. */
class MinecraftModController
{
    use MinecraftToolAccessTrait;
    use MinecraftContentTrait;

    private const TOOL = MinecraftTools::MODS;
    private const TYPE = ContentSource::MOD;
    private const DIRECTORY = '/mods';
    private const DISABLED = '.disabled';
    private const MAX_DEPENDENCIES = 25;

    /** Sources, Minecraft versions and what the server runs, to set the filters. */
    public function options(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, self::TOOL, SubuserPermissions::FILE_READ);
        if ($server instanceof Response) {
            return $server;
        }
        try {
            $current = $this->software($this->wings($server), $request, $server);
        } catch (\Throwable) {
            $current = ['software' => null, 'minecraft' => null];
        }

        return ApiResponse::success([
            'sources' => $this->sources(),
            'minecraft_versions' => array_column((new ModrinthPluginService())->getMinecraftVersions(), 'version'),
            'loader' => in_array($current['software'], ContentSource::LOADERS, true) ? $current['software'] : null,
            'software' => $current['software'],
            'minecraft' => $current['minecraft'],
        ]);
    }

    /** Every mod in the folder. Files put there by hand are looked up on Modrinth by their hash. */
    public function installed(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, self::TOOL, SubuserPermissions::FILE_READ);
        if ($server instanceof Response) {
            return $server;
        }

        try {
            $wings = $this->wings($server, 60);
            $files = $this->modFiles($wings, $request, $server);
            $current = $this->software($wings, $request, $server);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not read the mods folder', 'MOD_LIST_FAILED');
        }
        $records = MinecraftMod::forServer((int) $server['id']);
        $known = $this->identify($wings, $server, $files);
        $updates = $this->updates($records, $known, $files, $current);

        $mods = [];
        foreach ($files as $file => $entry) {
            $record = $records[self::enabledName($file)] ?? null;
            $match = $known[$file] ?? null;
            $mods[] = [
                'file' => $file,
                'enabled' => !str_ends_with($file, self::DISABLED),
                'size' => (int) ($entry['size'] ?? 0),
                'name' => $record['name'] ?? $match['name'] ?? null,
                'source' => $record['source'] ?? (isset($match['project_id']) ? 'modrinth' : null),
                'project_id' => $record['project_id'] ?? $match['project_id'] ?? null,
                'version_name' => $record['version_name'] ?? $match['version_name'] ?? null,
                'icon_url' => $match['icon_url'] ?? null,
                'url' => $match['url'] ?? null,
                // closed: looked up, but not published on Modrinth. unknown: could not be looked up.
                'status' => $record !== null || isset($match['project_id']) ? 'known' : ($match !== null ? 'closed' : 'unknown'),
                'update' => $updates[$file] ?? null,
            ];
        }
        usort($mods, static fn (array $a, array $b): int => strcasecmp($a['name'] ?? $a['file'], $b['name'] ?? $b['file']));

        return ApiResponse::success(['mods' => $mods, 'software' => $current['software'], 'minecraft' => $current['minecraft']]);
    }

    /** Install one version of a mod, replacing the installed one, plus the mods it requires. */
    public function install(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, self::TOOL, SubuserPermissions::FILE_CREATE);
        if ($server instanceof Response) {
            return $server;
        }
        $body = json_decode($request->getContent(), true);
        $source = self::field($body, 'source', 20);
        $projectId = self::field($body, 'project_id', 100);
        $versionId = self::field($body, 'version_id', 100);
        $withDependencies = !is_array($body) || ($body['dependencies'] ?? true) !== false;
        if (!in_array($source, $this->sources(), true)) {
            return self::unknownSource();
        }
        if ($projectId === '' || $versionId === '') {
            return ApiResponse::error('Select a mod and a version', 'MOD_VERSION_REQUIRED', 400);
        }

        try {
            $wings = $this->wings($server, 180);
            $files = $this->modFiles($wings, $request, $server);
            $current = $this->software($wings, $request, $server);
            $installed = $this->installedProjects($wings, $server, $files, $source);
            $downloads = $source === 'modrinth'
                ? self::modrinthDownloads($projectId, $versionId, $withDependencies ? $installed : null, $current)
                : self::curseForgeDownloads($projectId, $versionId, $withDependencies ? $installed : null, $current);
        } catch (ProviderException $e) {
            $this->failed($e, 'Could not install the mod', 'MOD_INSTALL_FAILED');

            return ApiResponse::error('This mod can only be downloaded from its website', 'MOD_NO_DOWNLOAD', 422);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not install the mod', 'MOD_INSTALL_FAILED');
        }

        $old = $installed[$projectId] ?? null;
        if ($old !== null && ($denied = $this->checkPermission($request, $server, SubuserPermissions::FILE_DELETE))) {
            return $denied;
        }
        $ignored = $this->userIgnoredFiles($request, $server);
        foreach ([...array_column($downloads, 'file'), ...array_filter([$old])] as $file) {
            if ($ignored->matches(self::DIRECTORY . '/' . $file)) {
                return $this->ignoredFilesDenied();
            }
        }

        $done = [];
        try {
            $api = $wings->getServer();
            $api->createDirectory($server['uuid'], ltrim(self::DIRECTORY, '/'), '/');
            foreach ($downloads as $mod) {
                $pulled = $api->pullFile($server['uuid'], $mod['url'], self::DIRECTORY, $mod['file'], true, false);
                if (!$pulled->isSuccessful()) {
                    throw new \RuntimeException($pulled->getError());
                }
                MinecraftMod::save((int) $server['id'], $mod);
                $done[] = $mod['file'];
            }
            if ($old !== null && $old !== $downloads[0]['file']) {
                $api->deleteFiles($server['uuid'], self::DIRECTORY, [$old]);
                MinecraftMod::forget((int) $server['id'], [self::enabledName($old)]);
            }
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not install the mod', 'MOD_INSTALL_FAILED');
        } finally {
            if ($done !== []) {
                $this->record($request, $server, 'minecraft_mod_installed', ['files' => $done, 'source' => $source]);
            }
        }

        return ApiResponse::success(['files' => $done]);
    }

    /** Turn mods on or off by renaming them. */
    public function toggle(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, self::TOOL, SubuserPermissions::FILE_UPDATE);
        if ($server instanceof Response) {
            return $server;
        }
        $body = json_decode($request->getContent(), true);
        $file = self::field($body, 'file', 255);
        $enable = is_array($body) && ($body['enabled'] ?? null) === true;

        try {
            $wings = $this->wings($server);
            $files = $this->modFiles($wings, $request, $server);
            if (!isset($files[$file])) {
                return self::notFound();
            }
            $name = self::enabledName($file) . ($enable ? '' : self::DISABLED);
            if ($name !== $file) {
                if (isset($files[$name])) {
                    return ApiResponse::error('A file with this name exists already', 'MOD_FILE_EXISTS', 409);
                }
                $renamed = $wings->getServer()->renameFiles($server['uuid'], self::DIRECTORY, [['from' => $file, 'to' => $name]]);
                if (!$renamed->isSuccessful()) {
                    throw new \RuntimeException($renamed->getError());
                }
            }
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not change the mod', 'MOD_TOGGLE_FAILED');
        }
        $this->record($request, $server, $enable ? 'minecraft_mod_enabled' : 'minecraft_mod_disabled', ['file' => self::enabledName($file)]);

        return ApiResponse::success(['file' => $name]);
    }

    public function delete(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, self::TOOL, SubuserPermissions::FILE_DELETE);
        if ($server instanceof Response) {
            return $server;
        }
        $file = self::field(json_decode($request->getContent(), true), 'file', 255);

        try {
            $wings = $this->wings($server);
            if (!isset($this->modFiles($wings, $request, $server)[$file])) {
                return self::notFound();
            }
            $deleted = $wings->getServer()->deleteFiles($server['uuid'], self::DIRECTORY, [$file]);
            if (!$deleted->isSuccessful()) {
                throw new \RuntimeException($deleted->getError());
            }
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not delete the mod', 'MOD_DELETE_FAILED');
        }
        MinecraftMod::forget((int) $server['id'], [self::enabledName($file)]);
        $this->record($request, $server, 'minecraft_mod_deleted', ['file' => $file]);

        return ApiResponse::success(['file' => $file]);
    }

    /** @return array<string, array> file name => entry of every (disabled) jar in /mods */
    private function modFiles(Wings $wings, Request $request, array $server): array
    {
        $entries = $this->directory($wings, $request, $server, self::DIRECTORY);
        if ($entries === null) {
            // No folder yet is fine; a node that does not answer is not "no mods".
            $root = $this->directory($wings, $request, $server, '/');
            if ($root === null || in_array('mods', array_column($root, 'name'), true)) {
                throw new \RuntimeException('The node did not list the mods folder');
            }
            $entries = [];
        }
        $files = [];
        foreach ($entries as $entry) {
            $name = (string) ($entry['name'] ?? '');
            if (($entry['directory'] ?? false) !== true && preg_match('/\.jar(\.disabled)?$/i', $name) === 1) {
                $files[$name] = $entry;
            }
        }

        return $files;
    }

    /**
     * What Modrinth knows about the files. Files without an entry could not be looked up.
     *
     * @return array<string, array{hash: string, project_id?: string, version_id?: string, version_name?: string, name?: string, icon_url?: ?string, url?: string}>
     */
    private function identify(Wings $wings, array $server, array $files): array
    {
        $key = static fn (string $name, array $entry): string => 'mctools:mod:' . hash('sha256', json_encode([
            $server['uuid'], self::enabledName($name), $entry['size'] ?? 0, $entry['modified'] ?? $entry['modified_at'] ?? '',
        ]));
        $known = [];
        $missing = [];
        foreach ($files as $name => $entry) {
            $cached = Cache::get($key($name, $entry));
            if (is_array($cached)) {
                $known[$name] = $cached;
            } else {
                $missing[] = $name;
            }
        }
        try {
            $hashes = [];
            foreach (array_chunk($missing, 40) as $chunk) {
                $response = $wings->getServer()->getFileFingerprints($server['uuid'], $chunk, 'sha512', self::DIRECTORY);
                if (!$response->isSuccessful()) {
                    break;
                }
                $hashes += self::fingerprints($response->getData(), $chunk);
            }
            if ($hashes === []) {
                return $known;
            }
            $modrinth = new ModrinthContent(self::TYPE);
            $versions = $modrinth->byHash(array_values($hashes));
            $projects = $modrinth->projects(array_column($versions, 'project_id'));
            foreach ($hashes as $name => $hash) {
                $version = $versions[$hash] ?? null;
                $project = $version !== null ? ($projects[$version['project_id']] ?? []) : [];
                $known[$name] = $version === null ? ['hash' => $hash] : [
                    'hash' => $hash,
                    'project_id' => (string) $version['project_id'],
                    'version_id' => (string) $version['id'],
                    'version_name' => (string) $version['version_number'],
                    'name' => (string) ($project['title'] ?? $version['name']),
                    'icon_url' => $project['icon_url'] ?? null,
                    'url' => 'https://modrinth.com/mod/' . rawurlencode((string) ($project['slug'] ?? $version['project_id'])),
                ];
                Cache::put($key($name, $files[$name]), $known[$name], 1440);
            }
        } catch (\Throwable $e) {
            \App\App::getInstance(true)->getLogger()->warning('Could not look up the mods: ' . $e->getMessage());
        }

        return $known;
    }

    /** Daemons answer with a map or a list of {file, fingerprint}. */
    private static function fingerprints(mixed $data, array $names): array
    {
        $found = [];
        $data = is_array($data) ? ($data['fingerprints'] ?? $data['files'] ?? $data) : [];
        foreach ($data as $key => $value) {
            $name = is_array($value) ? ($value['file'] ?? $value['name'] ?? $value['path'] ?? $key) : $key;
            $hash = is_array($value) ? ($value['fingerprint'] ?? $value['hash'] ?? $value['sha512'] ?? '') : $value;
            $name = basename((string) $name);
            if (in_array($name, $names, true) && is_string($hash) && preg_match('/^[a-f0-9]{128}$/i', $hash) === 1) {
                $found[$name] = strtolower($hash);
            }
        }

        return $found;
    }

    /** @return array<string, array{version_id: string, version_name: string}> file name => newer version */
    private function updates(array $records, array $known, array $files, array $current): array
    {
        $loader = $current['software'];
        $minecraft = $current['minecraft'];
        if ($minecraft === null || !in_array($loader, ContentSource::LOADERS, true)) {
            return [];
        }
        $updates = [];
        $sources = $this->sources();
        foreach (array_keys($files) as $file) {
            $record = $records[self::enabledName($file)] ?? null;
            $source = $record['source'] ?? 'modrinth';
            $projectId = $record['project_id'] ?? $known[$file]['project_id'] ?? null;
            $versionId = $record['version_id'] ?? $known[$file]['version_id'] ?? null;
            if ($projectId === null || !in_array($source, $sources, true)) {
                continue;
            }
            try {
                $versions = ContentSource::make($source, self::TYPE)->versions($projectId, $minecraft, $loader);
            } catch (\Throwable) {
                continue;
            }
            $position = array_search($versionId, array_column($versions, 'id'), true);
            $wantsRelease = $position === false || $versions[$position]['channel'] === 'release';
            foreach (array_slice($versions, 0, $position === false ? null : $position) as $version) {
                if (!$wantsRelease || $version['channel'] === 'release') {
                    $updates[$file] = ['version_id' => $version['id'], 'version_name' => $version['name']];
                    break;
                }
            }
        }

        return $updates;
    }

    /** @return array<string, string> project ID => file, for the mods from $source */
    private function installedProjects(Wings $wings, array $server, array $files, string $source): array
    {
        $projects = [];
        $known = $source === 'modrinth' ? $this->identify($wings, $server, $files) : [];
        $records = MinecraftMod::forServer((int) $server['id']);
        foreach (array_keys($files) as $file) {
            $record = $records[self::enabledName($file)] ?? null;
            $id = $record !== null ? ($record['source'] === $source ? $record['project_id'] : null) : ($known[$file]['project_id'] ?? null);
            if ($id !== null) {
                $projects[$id] = $file;
            }
        }

        return $projects;
    }

    /**
     * The mod itself first, then what it requires and is not installed yet.
     *
     * @param array<string, string>|null $installed null: without dependencies
     */
    private static function modrinthDownloads(string $projectId, string $versionId, ?array $installed, array $current): array
    {
        $source = new ModrinthContent(self::TYPE);
        $first = $source->version($versionId);
        if (($first['project_id'] ?? '') !== $projectId) {
            throw new ProviderException('This version belongs to another mod');
        }
        $loaders = array_values(array_intersect(ContentSource::LOADERS, $first['loaders'] ?? []));
        $loader = in_array($current['software'], $loaders, true) ? $current['software'] : ($loaders[0] ?? '');
        $minecraft = in_array($current['minecraft'], $first['game_versions'] ?? [], true) ? $current['minecraft'] : (string) (array_slice($first['game_versions'] ?? [], -1)[0] ?? '');

        $queue = [$first];
        $picked = [];
        while ($queue !== [] && count($picked) <= self::MAX_DEPENDENCIES) {
            $version = array_shift($queue);
            $id = (string) $version['project_id'];
            if (isset($picked[$id])) {
                continue;
            }
            $picked[$id] = $version;
            foreach ($installed === null ? [] : ($version['dependencies'] ?? []) as $dependency) {
                $needed = (string) ($dependency['project_id'] ?? '');
                if (($dependency['dependency_type'] ?? '') !== 'required' || $needed === '' || isset($picked[$needed]) || isset($installed[$needed])) {
                    continue;
                }
                $match = !empty($dependency['version_id']) ? $source->version((string) $dependency['version_id']) : $source->newest($needed, $minecraft, $loader);
                if ($match !== null) {
                    $queue[] = $match;
                }
            }
        }
        $projects = $source->projects(array_keys($picked));

        return array_values(array_map(static function (array $version) use ($projects): array {
            $file = ModrinthContent::primaryFile($version) ?? throw new ProviderException('This version has no download');

            return [
                'url' => (string) $file['url'],
                'file' => MinecraftTools::jarFileName((string) $file['filename'], (string) $version['project_id']),
                'source' => 'modrinth',
                'project_id' => (string) $version['project_id'],
                'version_id' => (string) $version['id'],
                'name' => (string) ($projects[$version['project_id']]['title'] ?? $version['name']),
                'version_name' => (string) $version['version_number'],
            ];
        }, $picked));
    }

    private static function curseForgeDownloads(string $projectId, string $versionId, ?array $installed, array $current): array
    {
        $source = new CurseForgeContent(self::TYPE);
        $queue = [$source->file($projectId, $versionId)];
        $picked = [];
        while ($queue !== [] && count($picked) <= self::MAX_DEPENDENCIES) {
            $file = array_shift($queue);
            $id = (string) ($file['modId'] ?? $projectId);
            if (isset($picked[$id])) {
                continue;
            }
            $picked[$id] = $file;
            foreach ($installed === null ? [] : ($file['dependencies'] ?? []) as $dependency) {
                $needed = (string) ($dependency['modId'] ?? '');
                // 3 is "required".
                if (($dependency['relationType'] ?? 0) !== 3 || isset($picked[$needed]) || isset($installed[$needed])) {
                    continue;
                }
                $loader = in_array($current['software'], ContentSource::LOADERS, true) ? $current['software'] : '';
                $newest = $source->versions($needed, (string) $current['minecraft'], $loader)[0] ?? null;
                if ($newest !== null) {
                    $queue[] = $source->file($needed, $newest['id']);
                }
            }
        }
        $projects = $source->projects(array_map(intval(...), array_keys($picked)));
        $downloads = [];
        foreach ($picked as $id => $file) {
            $url = CurseForgeContent::downloadUrl($file);
            if ($url === null) {
                if ((string) $id === $projectId) {
                    throw new ProviderException('The author only allows downloads on CurseForge');
                }
                continue;
            }
            $downloads[] = [
                'url' => $url,
                'file' => MinecraftTools::jarFileName((string) $file['fileName'], (string) $id),
                'source' => 'curseforge',
                'project_id' => (string) $id,
                'version_id' => (string) $file['id'],
                'name' => (string) ($projects[(int) $id]['name'] ?? $file['displayName']),
                'version_name' => (string) $file['displayName'],
            ];
        }

        return $downloads;
    }

    private static function enabledName(string $file): string
    {
        return str_ends_with($file, self::DISABLED) ? substr($file, 0, -strlen(self::DISABLED)) : $file;
    }

    private static function notFound(): Response
    {
        return ApiResponse::error('This mod is not on the server', 'MOD_NOT_FOUND', 404);
    }
}
