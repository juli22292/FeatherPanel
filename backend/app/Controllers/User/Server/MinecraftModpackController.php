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
use App\Chat\MinecraftInstall;
use App\Services\MinecraftTools\InstallRunner;
use App\Services\MinecraftTools\MinecraftTools;
use App\Services\MinecraftTools\ModpackPlanner;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\MinecraftTools\Content\ContentSource;
use App\Services\MinecraftTools\Providers\ProviderException;
use App\Services\MinecraftTools\Providers\ModrinthPluginService;

/** Built-in Minecraft Modpack Manager: search modpacks and install them with their server software. */
class MinecraftModpackController
{
    use MinecraftToolAccessTrait;
    use MinecraftContentTrait;

    private const TOOL = MinecraftTools::MODPACKS;
    private const TYPE = ContentSource::MODPACK;

    /** Sources, a running installation, the installed modpack and the history. */
    public function overview(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, self::TOOL, SubuserPermissions::FILE_READ);
        if ($server instanceof Response) {
            return $server;
        }

        try {
            $job = InstallRunner::current($this->wings($server), $server);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not read the server files', 'MINECRAFT_FILES_FAILED');
        }
        $installed = MinecraftInstall::latestInstalled((int) $server['id'], MinecraftInstall::MODPACK);
        $update = null;
        if ($installed !== null && in_array($installed['source'], $this->sources(), true)) {
            try {
                $versions = ContentSource::make($installed['source'], self::TYPE)->versions($installed['project_id']);
                $position = array_search($installed['version_id'], array_column($versions, 'id'), true);
                foreach (array_slice($versions, 0, $position ?: 0) as $version) {
                    if ($version['channel'] === 'release') {
                        $update = ['id' => $version['id'], 'name' => $version['name']];
                        break;
                    }
                }
            } catch (\Throwable) {
                // Without an answer from the source there is just no update to show.
            }
        }

        return ApiResponse::success([
            'sources' => $this->sources(),
            'minecraft_versions' => array_column((new ModrinthPluginService())->getMinecraftVersions(), 'version'),
            'job' => $job === null ? null : self::present($job),
            'installed' => $installed === null ? null : [...self::present($installed), 'update' => $update],
            'history' => array_map(self::present(...), MinecraftInstall::history((int) $server['id'], MinecraftInstall::MODPACK)),
        ]);
    }

    public function install(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, self::TOOL, SubuserPermissions::FILE_CREATE, SubuserPermissions::FILE_DELETE, SubuserPermissions::SETTINGS_REINSTALL);
        if ($server instanceof Response) {
            return $server;
        }
        $body = json_decode($request->getContent(), true);
        $source = self::field($body, 'source', 20);
        $projectId = self::field($body, 'project_id', 100);
        $versionId = self::field($body, 'version_id', 100);
        $clean = is_array($body) && ($body['delete_files'] ?? false) === true;
        if (!in_array($source, $this->sources(), true) || $projectId === '' || $versionId === '') {
            return ApiResponse::error('Select a modpack and a version', 'MODPACK_VERSION_REQUIRED', 400);
        }

        try {
            $wings = $this->wings($server, 60);
            InstallRunner::current($wings, $server);
            if (!InstallRunner::isFree($server)) {
                return ApiResponse::error('The server is busy with another installation', 'MINECRAFT_INSTALL_RUNNING', 409);
            }
            $plan = (new ModpackPlanner())->plan($source, $projectId, $versionId);
            $previous = MinecraftInstall::latestInstalled((int) $server['id'], MinecraftInstall::MODPACK);
            $java = InstallRunner::fitJava($wings, $server, $plan['minecraft'], $this->checkPermission($request, $server, SubuserPermissions::STARTUP_DOCKER_IMAGE) === null);
            InstallRunner::start($wings, $server, [
                'kind' => MinecraftInstall::MODPACK,
                'source' => $source,
                'project_id' => $projectId,
                'version_id' => $versionId,
                'name' => $plan['name'],
                'version_name' => $plan['version_name'],
                'minecraft_version' => $plan['minecraft'],
                'loader' => $plan['loader_name'],
                'files' => $plan['files'],
                'skipped' => $plan['skipped'],
            ], [
                'clean' => $clean ? 'all' : 'mods',
                'remove' => $previous['files'] ?? [],
                'pack' => $plan['pack'],
                'downloads' => $plan['downloads'],
                'loader' => $plan['loader'],
            ]);
        } catch (ProviderException $e) {
            $this->failed($e, 'Could not prepare the modpack', 'MODPACK_INSTALL_FAILED');

            return ApiResponse::error('This version cannot be installed automatically. Try another version or download it from its website', 'MODPACK_NOT_INSTALLABLE', 422);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not start the installation of the modpack', 'MODPACK_INSTALL_FAILED');
        }
        $this->record($request, $server, 'minecraft_modpack_installed', [
            'name' => $plan['name'],
            'version' => $plan['version_name'],
            'source' => $source,
            'delete_files' => $clean,
        ]);

        return ApiResponse::success(['java' => $java, 'files' => count($plan['files']), 'skipped' => $plan['skipped']]);
    }

    /** Forget the installed modpack, and delete the files it downloaded when asked to. */
    public function remove(Request $request, string $uuidShort, int $id): Response
    {
        $server = $this->toolServer($request, $uuidShort, self::TOOL, SubuserPermissions::FILE_DELETE);
        if ($server instanceof Response) {
            return $server;
        }
        $install = MinecraftInstall::find((int) $server['id'], $id);
        if ($install === null || $install['kind'] !== MinecraftInstall::MODPACK || $install['status'] !== 'installed') {
            return ApiResponse::error('This modpack is not installed on the server', 'MODPACK_NOT_FOUND', 404);
        }
        $deleteFiles = $request->query->get('files') === '1';
        if ($deleteFiles) {
            $ignored = $this->userIgnoredFiles($request, $server);
            // A server pack has no list of its files: its mods folder is the modpack.
            $files = $install['files'] ?: ['mods'];
            foreach ($files as $file) {
                if ($ignored->matches('/' . $file)) {
                    return $this->ignoredFilesDenied();
                }
            }
            try {
                $wings = $this->wings($server, 60);
                foreach (array_chunk($files, 100) as $chunk) {
                    $deleted = $wings->getServer()->deleteFiles($server['uuid'], '/', $chunk);
                    if (!$deleted->isSuccessful()) {
                        throw new \RuntimeException($deleted->getError());
                    }
                }
            } catch (\Throwable $e) {
                return $this->failed($e, 'Could not delete the files of the modpack', 'MODPACK_DELETE_FAILED');
            }
        }
        MinecraftInstall::update($id, ['status' => 'removed']);
        $this->record($request, $server, 'minecraft_modpack_removed', ['name' => $install['name'], 'files' => $deleteFiles]);

        return ApiResponse::success(['id' => $id]);
    }

    private static function present(array $install): array
    {
        return [
            'id' => (int) $install['id'],
            'kind' => $install['kind'],
            'source' => $install['source'],
            'project_id' => $install['project_id'],
            'version_id' => $install['version_id'],
            'name' => $install['name'],
            'version_name' => $install['version_name'],
            'minecraft' => $install['minecraft_version'],
            'loader' => $install['loader'],
            'status' => $install['status'],
            'error' => $install['error'],
            'files' => count($install['files'] ?? []),
            'skipped' => $install['skipped'] ?? [],
            'created_at' => $install['created_at'],
        ];
    }
}
