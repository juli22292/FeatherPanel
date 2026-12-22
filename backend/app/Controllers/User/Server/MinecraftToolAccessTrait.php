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
use App\Chat\Node;
use App\Chat\Spell;
use App\Chat\Server;
use App\Chat\ServerActivity;
use App\Helpers\ApiResponse;
use App\Services\Wings\Wings;
use App\Services\MinecraftTools\MinecraftTools;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Shared checks of the built-in Minecraft tools: the server always comes from the route. */
trait MinecraftToolAccessTrait
{
    use CheckSubuserPermissionsTrait;
    use GuardsUserIgnoredFiles;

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
        if (!MinecraftTools::allows(Spell::getSpellById((int) $server['spell_id']), MinecraftTools::settings()[$tool])) {
            return ApiResponse::error('This tool is not available for this server', 'MINECRAFT_TOOL_DISABLED', 403);
        }

        return $server;
    }

    private function wings(array $server, int $timeout = 30): Wings
    {
        $node = Node::getNodeById((int) $server['node_id']);
        if (!$node) {
            throw new \RuntimeException('Node not found');
        }

        return new Wings($node['fqdn'], $node['daemonListen'], $node['scheme'], $node['daemon_token'], $timeout);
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

    private function failed(\Throwable $e, string $message, string $code, int $status = 502): Response
    {
        App::getInstance(true)->getLogger()->error($message . ': ' . $e->getMessage());

        return ApiResponse::error($message, $code, $status);
    }
}
