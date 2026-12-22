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
use App\Services\Wings\Wings;
use App\Services\MinecraftTools\InstallRunner;
use App\Services\MinecraftTools\InstallScript;
use App\Services\MinecraftTools\MinecraftTools;
use App\Services\MinecraftTools\VersionCatalog;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Built-in Minecraft Version Manager: change the server software and its version. */
class MinecraftVersionController
{
    use MinecraftToolAccessTrait;

    private const NEW_JAR = '.fp-new-server.jar';

    /** What runs now, a running installation, jar files to switch to and the history. */
    public function overview(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, MinecraftTools::VERSIONS, SubuserPermissions::FILE_READ);
        if ($server instanceof Response) {
            return $server;
        }

        try {
            $wings = $this->wings($server);
            $job = InstallRunner::current($wings, $server);
            $jar = InstallRunner::jar($server);
            $root = $this->directory($wings, $request, $server, '/') ?? throw new \RuntimeException('Could not list the server root');
            $jars = [];
            foreach ($root as $entry) {
                $name = (string) ($entry['name'] ?? '');
                if (($entry['directory'] ?? false) !== true && str_ends_with(strtolower($name), '.jar')) {
                    $jars[] = ['name' => $name, 'size' => (int) ($entry['size'] ?? 0), 'modified' => $entry['modified'] ?? $entry['modified_at'] ?? null, 'active' => $name === $jar];
                }
            }

            return ApiResponse::success([
                'software' => array_keys(VersionCatalog::SOFTWARE),
                'needs_reinstall' => array_keys(VersionCatalog::SOFTWARE, 'script', true),
                'current' => $this->software($wings, $request, $server),
                'jar' => $jar,
                'jars' => $jars,
                'previous_jar' => InstallScript::PREVIOUS_JAR,
                'job' => $job === null ? null : self::present($job),
                'history' => array_map(self::present(...), MinecraftInstall::history((int) $server['id'], MinecraftInstall::VERSION)),
            ]);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not read the server files', 'MINECRAFT_FILES_FAILED');
        }
    }

    public function versions(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, MinecraftTools::VERSIONS, SubuserPermissions::FILE_READ);
        if ($server instanceof Response) {
            return $server;
        }
        $software = self::text($request, 'software', 20);
        $version = self::text($request, 'version', 50);
        if (!isset(VersionCatalog::SOFTWARE[$software])) {
            return self::unknown();
        }

        try {
            $catalog = new VersionCatalog();

            return ApiResponse::success($version === ''
                ? ['versions' => $catalog->versions($software)]
                : ['builds' => $catalog->builds($software, $version), 'java' => $software === 'velocity' ? null : MinecraftTools::javaFor($version)]);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not load the versions of this server software', 'MINECRAFT_VERSIONS_FAILED');
        }
    }

    public function install(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, MinecraftTools::VERSIONS, SubuserPermissions::FILE_CREATE, SubuserPermissions::FILE_DELETE);
        if ($server instanceof Response) {
            return $server;
        }
        $body = json_decode($request->getContent(), true);
        $software = self::field($body, 'software', 20);
        $version = self::field($body, 'version', 50);
        $build = self::field($body, 'build', 100);
        if (!isset(VersionCatalog::SOFTWARE[$software]) || $version === '' || $build === '') {
            return self::unknown();
        }
        $viaScript = VersionCatalog::SOFTWARE[$software] === 'script';
        if ($viaScript && ($denied = $this->checkPermission($request, $server, SubuserPermissions::SETTINGS_REINSTALL))) {
            return $denied;
        }

        try {
            $loader = (new VersionCatalog())->loader($software, $version, $build);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not load the versions of this server software', 'MINECRAFT_VERSIONS_FAILED');
        }
        $minecraft = $loader['minecraft'];
        $record = [
            'kind' => MinecraftInstall::VERSION,
            'source' => $software,
            'project_id' => $version,
            'version_id' => $build,
            'name' => $software,
            'version_name' => $version,
            'minecraft_version' => $minecraft,
            'loader' => $software,
        ];

        try {
            $wings = $this->wings($server, 180);
            InstallRunner::current($wings, $server);
            if (!InstallRunner::isFree($server)) {
                return self::busy();
            }
            $java = InstallRunner::fitJava($wings, $server, $minecraft, $this->checkPermission($request, $server, SubuserPermissions::STARTUP_DOCKER_IMAGE) === null);
            if ($viaScript) {
                InstallRunner::start($wings, $server, $record, ['loader' => $loader]);
            } else {
                $this->replaceJar($wings, $server, $loader['url'], $loader['algo'] ?? '', $loader['sum'] ?? '');
                MinecraftInstall::create([...$record, 'server_id' => (int) $server['id'], 'status' => 'installed']);
            }
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not install this version', 'MINECRAFT_VERSION_INSTALL_FAILED');
        }
        $this->record($request, $server, 'minecraft_version_installed', ['software' => $software, 'version' => $version, 'build' => $build]);

        return ApiResponse::success(['running' => $viaScript, 'java' => $java]);
    }

    /** Start the server with another jar from its root folder: an uploaded one or the previous one. */
    public function useJar(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, MinecraftTools::VERSIONS, SubuserPermissions::FILE_UPDATE, SubuserPermissions::FILE_DELETE);
        if ($server instanceof Response) {
            return $server;
        }
        $file = self::field(json_decode($request->getContent(), true), 'file', 255);
        $jar = InstallRunner::jar($server);

        try {
            $wings = $this->wings($server, 60);
            InstallRunner::current($wings, $server);
            if (!InstallRunner::isFree($server)) {
                return self::busy();
            }
            $names = array_column($this->directory($wings, $request, $server, '/') ?? [], 'name');
            if ($file === $jar || !str_ends_with(strtolower($file), '.jar') || !in_array($file, $names, true)) {
                return ApiResponse::error('Select a jar file from the server folder', 'MINECRAFT_JAR_INVALID', 400);
            }
            $this->rename($wings, $server, $file, self::NEW_JAR);
            $this->swapJar($wings, $server, $jar, array_diff($names, [$file]));
            MinecraftInstall::create([
                'server_id' => (int) $server['id'],
                'kind' => MinecraftInstall::VERSION,
                'source' => 'custom',
                'version_id' => $file,
                'name' => 'custom',
                'version_name' => $file,
                'status' => 'installed',
            ]);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not switch the jar file', 'MINECRAFT_JAR_FAILED');
        }
        $this->record($request, $server, 'minecraft_jar_changed', ['file' => $file]);

        return ApiResponse::success(['jar' => $jar]);
    }

    /** Download the new jar next to the old one and only swap them once it has arrived. */
    private function replaceJar(Wings $wings, array $server, string $url, string $algo, string $sum): void
    {
        $files = $wings->getServer();
        $pulled = $files->pullFile($server['uuid'], $url, '/', self::NEW_JAR, true, false);
        if (!$pulled->isSuccessful()) {
            throw new \RuntimeException($pulled->getError());
        }
        if ($sum !== '') {
            $hash = $files->getFileFingerprints($server['uuid'], [self::NEW_JAR], $algo);
            // Daemons without this feature answer with an error: the download came over https either way.
            if ($hash->isSuccessful() && !str_contains(strtolower($hash->getRawBody()), strtolower($sum))) {
                $files->deleteFiles($server['uuid'], '/', [self::NEW_JAR]);
                throw new \RuntimeException('The checksum of the download does not match');
            }
        }
        $list = $files->listDirectory($server['uuid'], '/');
        $data = $list->isSuccessful() ? $list->getData() : throw new \RuntimeException($list->getError());
        $names = array_column(is_array($data) ? ($data['contents'] ?? $data['entries'] ?? $data['files'] ?? $data) : [], 'name');
        $this->swapJar($wings, $server, InstallRunner::jar($server), $names);
        // Left over from Forge these would start the wrong server.
        $old = array_values(array_intersect(['run.sh', 'unix_args.txt', 'quilt-server-launcher.properties', 'fabric-server-launcher.properties'], $names));
        if ($old !== []) {
            $files->deleteFiles($server['uuid'], '/', $old);
        }
    }

    /** NEW_JAR becomes the server jar, the old one stays as PREVIOUS_JAR. */
    private function swapJar(Wings $wings, array $server, string $jar, array $names): void
    {
        if (in_array($jar, $names, true)) {
            if (in_array(InstallScript::PREVIOUS_JAR, $names, true)) {
                $wings->getServer()->deleteFiles($server['uuid'], '/', [InstallScript::PREVIOUS_JAR]);
            }
            $this->rename($wings, $server, $jar, InstallScript::PREVIOUS_JAR);
        }
        $this->rename($wings, $server, self::NEW_JAR, $jar);
    }

    private function rename(Wings $wings, array $server, string $from, string $to): void
    {
        $renamed = $wings->getServer()->renameFiles($server['uuid'], '/', [['from' => $from, 'to' => $to]]);
        if (!$renamed->isSuccessful()) {
            throw new \RuntimeException($renamed->getError());
        }
    }

    private static function present(array $install): array
    {
        return [
            'id' => (int) $install['id'],
            'kind' => $install['kind'],
            'software' => $install['source'],
            'name' => $install['name'],
            'version' => $install['version_name'],
            'build' => $install['version_id'],
            'status' => $install['status'],
            'error' => $install['error'],
            'created_at' => $install['created_at'],
        ];
    }

    private static function unknown(): Response
    {
        return ApiResponse::error('Select a server software, version and build', 'MINECRAFT_VERSION_INVALID', 400);
    }

    private static function busy(): Response
    {
        return ApiResponse::error('The server is busy with another installation', 'MINECRAFT_INSTALL_RUNNING', 409);
    }
}
