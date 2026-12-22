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

namespace App\Services\MinecraftTools;

use App\Chat\Node;
use App\Chat\Spell;
use App\Chat\Server;
use App\Chat\ServerVariable;
use App\Chat\MinecraftInstall;
use App\Services\Wings\Wings;

/**
 * Runs an InstallScript in the install container of a server: the panel asks the daemon for a
 * reinstall and hands it the script of the tool instead of the one of the spell.
 */
final class InstallRunner
{
    /** Name of the jar the server starts. */
    public static function jar(array $server): string
    {
        return MinecraftTools::serverJar(ServerVariable::getServerVariablesWithDetails((int) $server['id']));
    }

    /** Whether the server can take a new installation right now. */
    public static function isFree(array $server): bool
    {
        return !in_array($server['status'] ?? '', [Server::STATUS_INSTALLING, 'suspended', 'restoring_backup', 'transferring'], true)
            && (int) ($server['suspended'] ?? 0) === 0
            && MinecraftInstall::active((int) $server['id']) === null;
    }

    /**
     * @param array<string, mixed> $record columns of the install record
     * @param array<string, mixed> $plan see InstallScript::build(), without id and jar
     */
    public static function start(Wings $wings, array $server, array $record, array $plan): int
    {
        $id = MinecraftInstall::create([...$record, 'server_id' => (int) $server['id'], 'status' => 'pending']);
        try {
            MinecraftInstall::update($id, ['plan' => [
                'container_image' => InstallScript::image($plan['loader']['minecraft']),
                'entrypoint' => '/bin/bash',
                'script' => InstallScript::build([...$plan, 'id' => $id, 'jar' => self::jar($server)]),
            ]]);
            $since = new \DateTimeImmutable();
            $response = $wings->getServer()->reinstallServer($server['uuid']);
            if (!$response->isSuccessful()) {
                throw new \RuntimeException($response->getError());
            }
            Server::markInstalling((int) $server['id'], $since);
        } catch (\Throwable $e) {
            MinecraftInstall::update($id, ['status' => 'failed', 'error' => 'The node did not start the installation', 'plan' => null]);
            throw $e;
        }

        return $id;
    }

    /** The running job of a server. Reads the result the script left, once the daemon is done. */
    public static function current(Wings $wings, array $server): ?array
    {
        $job = MinecraftInstall::active((int) $server['id']);
        if ($job === null || $job['status'] !== 'finished') {
            return $job;
        }
        $file = InstallScript::resultFile((int) $job['id']);
        $response = $wings->getServer()->getFileContentsRaw($server['uuid'], $file);
        if (!$response->isSuccessful() && $response->getStatusCode() !== 404 && (int) $job['idle_minutes'] < 10) {
            // The node is busy or away: ask again later.
            return $job;
        }
        $result = $response->isSuccessful() ? trim($response->getRawBody()) : 'error:The installation ended without a result, see the install log';
        MinecraftInstall::update((int) $job['id'], $result === 'ok'
            ? ['status' => 'installed', 'error' => null]
            : ['status' => 'failed', 'error' => (string) preg_replace('/^error:/', '', $result)]);
        $wings->getServer()->deleteFiles($server['uuid'], '/', [ltrim($file, '/')]);

        return null;
    }

    /**
     * Switch the server to a Docker image with the Java version $minecraft needs.
     *
     * @return array{java: int, image: ?string, ready: bool} ready: the server runs a fitting Java now
     */
    public static function fitJava(Wings $wings, array $server, string $minecraft, bool $allowed): array
    {
        $java = $minecraft === '' ? 21 : MinecraftTools::javaFor($minecraft);
        $spell = Spell::getSpellById((int) $server['spell_id']) ?? [];
        $current = (string) ($server['image'] ?? '');
        $image = MinecraftTools::betterImage($current, Spell::parseDockerImages($spell['docker_images'] ?? null), $java);
        if ($image === null) {
            $found = MinecraftTools::imageJava($current);

            return ['java' => $java, 'image' => null, 'ready' => $found !== null && ($found === $java || ($java >= 17 && $found > $java))];
        }
        if (!$allowed || !Server::updateServerById((int) $server['id'], ['image' => $image])) {
            return ['java' => $java, 'image' => null, 'ready' => false];
        }
        $wings->getServer()->syncServer($server['uuid']);

        return ['java' => $java, 'image' => $image, 'ready' => true];
    }

    public static function connect(array $server, int $timeout): Wings
    {
        $node = Node::getNodeById((int) $server['node_id']) ?? throw new \RuntimeException('Node not found');

        return Wings::fromNode($node, $timeout);
    }
}
