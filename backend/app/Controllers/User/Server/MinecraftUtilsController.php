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

use App\Chat\Node;
use App\Chat\Allocation;
use App\SubuserPermissions;
use App\Helpers\ApiResponse;
use App\Services\Wings\Wings;
use App\Helpers\PlayerStatusService;
use App\Services\MinecraftTools\MinecraftTools;
use App\Services\MinecraftTools\VotifierClient;
use App\Services\MinecraftTools\PlaceholderList;
use App\Services\MinecraftTools\VotifierException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Built-in Minecraft Utils: MOTD, worlds, placeholders and a vote test. The text tools need no server. */
class MinecraftUtilsController
{
    use MinecraftToolAccessTrait;

    private const TOOL = MinecraftTools::UTILS;
    private const LEVEL_TYPES = ['minecraft:normal', 'minecraft:flat', 'minecraft:large_biomes', 'minecraft:amplified'];

    /** What the page shows about this server: message of the day, worlds, addresses. */
    public function overview(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, self::TOOL, SubuserPermissions::FILE_READ, SubuserPermissions::FILE_READ_CONTENT);
        if ($server instanceof Response) {
            return $server;
        }

        try {
            $wings = $this->wings($server);
            $root = array_column($this->directory($wings, $request, $server, '/') ?? throw new \RuntimeException('Could not list the server root'), 'name');
            $properties = $this->serverProperties($wings, $request, $server);
            $worlds = $this->worlds($wings, $request, $server);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not read the server files', 'MINECRAFT_FILES_FAILED');
        }

        return ApiResponse::success([
            'motd' => $properties['motd'] ?? null,
            'max_players' => (int) ($properties['max-players'] ?? 20),
            'has_properties' => in_array('server.properties', $root, true),
            'has_icon' => in_array('server-icon.png', $root, true),
            'main_world' => $properties['level-name'] ?? 'world',
            'worlds' => $worlds,
            'running' => ($server['status'] ?? '') === 'running',
            'ports' => array_values(array_map(static fn (array $allocation): int => (int) $allocation['port'], Allocation::getByServerId((int) $server['id']))),
        ]);
    }

    public function saveMotd(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, self::TOOL, SubuserPermissions::FILE_READ_CONTENT, SubuserPermissions::FILE_UPDATE);
        if ($server instanceof Response) {
            return $server;
        }
        $body = json_decode($request->getContent(), true);
        $motd = is_array($body) ? ($body['motd'] ?? null) : null;
        if (!is_string($motd) || mb_strlen($motd) > 1000 || substr_count($motd, "\n") > 1) {
            return ApiResponse::error('The message can have two lines', 'MOTD_INVALID', 400);
        }

        return $this->saveProperties($request, $server, ['motd' => $motd], 'minecraft_motd_saved');
    }

    /** Make another world the main one. A name that does not exist yet is generated on the next start. */
    public function saveWorld(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, self::TOOL, SubuserPermissions::FILE_READ_CONTENT, SubuserPermissions::FILE_UPDATE);
        if ($server instanceof Response) {
            return $server;
        }
        $body = json_decode($request->getContent(), true);
        $name = self::field($body, 'name', 64);
        $type = self::field($body, 'type', 40);
        if (preg_match('/^[A-Za-z0-9_][A-Za-z0-9 _.-]*$/', $name) !== 1 || in_array(strtolower($name), self::NOT_WORLDS, true)) {
            return ApiResponse::error('Enter a valid world name', 'WORLD_NAME_INVALID', 400);
        }
        $values = ['level-name' => $name];
        if (is_array($body) && ($body['create'] ?? false) === true) {
            if (!in_array($type, self::LEVEL_TYPES, true)) {
                return ApiResponse::error('Select a world type', 'WORLD_TYPE_INVALID', 400);
            }
            $values += ['level-seed' => preg_replace('/[\x00-\x1f]/', '', self::field($body, 'seed', 100)) ?? '', 'level-type' => $type];
        }

        return $this->saveProperties($request, $server, $values, 'minecraft_world_selected');
    }

    public function placeholders(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, self::TOOL, SubuserPermissions::FILE_READ);
        if ($server instanceof Response) {
            return $server;
        }
        try {
            return ApiResponse::success(['expansions' => PlaceholderList::get()]);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not load the placeholder list', 'PLACEHOLDERS_FAILED');
        }
    }

    /** Send a test vote to a port of this server. An empty key is read from the Votifier plugin. */
    public function vote(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, self::TOOL, SubuserPermissions::CONTROL_CONSOLE);
        if ($server instanceof Response) {
            return $server;
        }
        $body = json_decode($request->getContent(), true);
        $player = self::field($body, 'player', 17);
        $service = self::field($body, 'service', 60) ?: 'Test vote';
        $protocol = self::field($body, 'protocol', 2);
        $key = self::field($body, 'key', 2000);
        $port = is_array($body) && is_int($body['port'] ?? null) ? $body['port'] : 0;
        if (preg_match('/^[.*]?[A-Za-z0-9_]{1,16}$/', $player) !== 1) {
            return ApiResponse::error('Enter a valid player name', 'PLAYER_INVALID', 400);
        }
        if (preg_match('/^[\w .:\/-]+$/', $service) !== 1 || !in_array($protocol, ['v1', 'v2'], true)) {
            return ApiResponse::error('Check the details of the vote', 'VOTE_INVALID', 400);
        }
        // Only ports of this server, so the panel cannot be used to reach anything else.
        $allocation = Allocation::getByServerIdAndPort((int) $server['id'], $port);
        if ($allocation === null) {
            return ApiResponse::error('This port does not belong to the server', 'VOTE_PORT_INVALID', 400);
        }

        try {
            if ($key === '') {
                $denied = $this->checkAllPermissions($request, $server, [SubuserPermissions::FILE_READ, SubuserPermissions::FILE_READ_CONTENT]);
                if ($denied !== null) {
                    return $denied;
                }
                $key = $this->votifierKey($this->wings($server), $request, $server, $protocol);
                if ($key === null) {
                    return ApiResponse::error('No Votifier key was found on the server', 'VOTE_KEY_MISSING', 422);
                }
            }
            $node = Node::getNodeById((int) $server['node_id']) ?? [];
            $host = PlayerStatusService::resolveQueryIp((string) $allocation['ip'], [
                'node_public_ip' => $node['public_ip_v4'] ?? null,
                'node_fqdn' => $node['fqdn'] ?? null,
            ]);
            VotifierClient::vote($host, $port, $player, $service, $protocol === 'v1' ? $key : '', $protocol === 'v2' ? $key : '');
        } catch (VotifierException $e) {
            return match ($e->getMessage()) {
                'unreachable' => ApiResponse::error('Nothing answers on this port', 'VOTE_UNREACHABLE', 422),
                'no_votifier' => ApiResponse::error('This port does not belong to Votifier', 'VOTE_NO_VOTIFIER', 422),
                'no_v2' => ApiResponse::error('This Votifier only knows the old protocol', 'VOTE_NO_V2', 422),
                'bad_key' => ApiResponse::error('The public key is not valid', 'VOTE_KEY_INVALID', 422),
                'rejected' => ApiResponse::error('Votifier refused the vote', 'VOTE_REJECTED', 422),
                default => ApiResponse::error('Votifier did not answer', 'VOTE_NO_ANSWER', 422),
            };
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not send the vote', 'VOTE_FAILED');
        }
        $this->record($request, $server, 'minecraft_vote_tested', ['player' => $player, 'port' => $port]);

        return ApiResponse::success(['protocol' => $protocol]);
    }

    private function votifierKey(Wings $wings, Request $request, array $server, string $protocol): ?string
    {
        foreach (['Votifier', 'NuVotifier', 'VotifierPlus'] as $plugin) {
            if ($protocol === 'v1') {
                $key = $this->readText($wings, $request, $server, '/plugins/' . $plugin . '/rsa/public.key');
            } else {
                $config = $this->readText($wings, $request, $server, '/plugins/' . $plugin . '/config.yml') ?? '';
                $key = preg_match('/^tokens:\s*\R(?:\s*#.*\R)*\s+default:\s*[\'"]?([^\s\'"]+)/m', $config, $match) === 1 ? $match[1] : null;
            }
            if ($key !== null && trim($key) !== '') {
                return trim($key);
            }
        }

        return null;
    }

    private function saveProperties(Request $request, array $server, array $values, string $event): Response
    {
        if ($this->userIgnoredFiles($request, $server)->matches('/server.properties')) {
            return $this->ignoredFilesDenied();
        }
        try {
            $wings = $this->wings($server);
            $content = $this->readText($wings, $request, $server, '/server.properties');
            if ($content === null || trim($content) === '') {
                return ApiResponse::error('Start the server once so it creates server.properties', 'SERVER_PROPERTIES_MISSING', 409);
            }
            $written = $wings->getServer()->writeFile($server['uuid'], '/server.properties', MinecraftTools::withProperties($content, $values));
            if (!$written->isSuccessful()) {
                throw new \RuntimeException($written->getError());
            }
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not save server.properties', 'SERVER_PROPERTIES_FAILED');
        }
        $this->record($request, $server, $event, $values);

        return ApiResponse::success(['running' => ($server['status'] ?? '') === 'running']);
    }
}
