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

use GuzzleHttp\Client;
use App\SubuserPermissions;
use App\Helpers\ApiResponse;
use App\Services\Wings\Wings;
use App\Helpers\PlayerStatusService;
use App\Services\MinecraftTools\NbtReader;
use App\Services\MinecraftTools\PlayerData;
use App\Services\MinecraftTools\MinecraftTools;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Built-in Minecraft Player Manager: who plays on the server, what they carry, and the usual moderation.
 *
 * A running server gets console commands. While it is off, the same is written to its JSON files.
 */
class MinecraftPlayerController
{
    use MinecraftToolAccessTrait;

    private const TOOL = MinecraftTools::PLAYERS;
    private const NAME = '/^[.*]?[A-Za-z0-9_]{1,16}$/';
    private const UUID = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/';
    private const MAX_PLAYERS = 2000;
    private const GAMEMODES = ['survival', 'creative', 'adventure', 'spectator'];
    /** Actions that also work while the server is off, by changing its files. */
    private const OFFLINE = ['op', 'deop', 'whitelist-add', 'whitelist-remove', 'whitelist-on', 'whitelist-off', 'ban', 'pardon', 'ban-ip', 'pardon-ip'];
    private const LIVE = ['kick', 'message', 'teleport', 'gamemode'];

    /** Everyone the server knows, with their state, and the blocked addresses. */
    public function players(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, self::TOOL, SubuserPermissions::FILE_READ, SubuserPermissions::FILE_READ_CONTENT);
        if ($server instanceof Response) {
            return $server;
        }

        try {
            $wings = $this->wings($server);
            $root = array_column($this->root($wings, $request, $server), 'name');
            $read = fn (string $file): array => in_array($file, $root, true) ? $this->readList($wings, $request, $server, $file, false) : [];
            $cache = $read('usercache.json');
            $ops = $read('ops.json');
            $whitelist = $read('whitelist.json');
            $bans = $read('banned-players.json');
            $ipBans = $read('banned-ips.json');
            $properties = $this->serverProperties($wings, $request, $server);
            $files = $this->playerFiles($wings, $request, $server, self::mainWorld($properties));
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not read the players', 'PLAYERS_LIST_FAILED');
        }

        $players = [];
        $player = static function (array $entry) use (&$players): ?string {
            $uuid = strtolower((string) ($entry['uuid'] ?? ''));
            if (preg_match(self::UUID, $uuid) !== 1) {
                return null;
            }
            $players[$uuid] ??= ['uuid' => $uuid, 'name' => null, 'online' => false, 'op' => false, 'whitelisted' => false, 'banned' => false, 'ban_reason' => null, 'last_seen' => null];
            if (is_string($entry['name'] ?? null) && $entry['name'] !== '') {
                $players[$uuid]['name'] = $entry['name'];
            }

            return $uuid;
        };
        foreach ($cache as $entry) {
            $player($entry);
        }
        foreach (['op' => $ops, 'whitelisted' => $whitelist, 'banned' => $bans] as $state => $entries) {
            foreach ($entries as $entry) {
                $uuid = $player($entry);
                if ($uuid !== null) {
                    $players[$uuid][$state] = true;
                    if ($state === 'banned') {
                        $players[$uuid]['ban_reason'] = is_string($entry['reason'] ?? null) ? $entry['reason'] : null;
                    }
                }
            }
        }
        foreach ($files as $uuid => $modified) {
            $player(['uuid' => $uuid]);
            $players[$uuid]['last_seen'] = $modified;
        }

        $running = self::isRunning($server);
        $status = $running ? PlayerStatusService::getPlayerStatus($uuidShort) : null;
        $names = [];
        foreach ($players as $uuid => $entry) {
            $names[strtolower((string) $entry['name'])] = $uuid;
        }
        foreach ($status['players'] ?? [] as $name) {
            if (!is_string($name) || preg_match(self::NAME, $name) !== 1) {
                continue;
            }
            $uuid = $names[strtolower($name)] ?? null;
            if ($uuid !== null) {
                $players[$uuid]['online'] = true;
            } else {
                $players['name:' . $name] = ['uuid' => null, 'name' => $name, 'online' => true, 'op' => false, 'whitelisted' => false, 'banned' => false, 'ban_reason' => null, 'last_seen' => null];
            }
        }
        $players = array_values($players);
        usort($players, static fn (array $a, array $b): int => [$b['online'], $b['last_seen'] ?? 0, strtolower((string) $a['name'])] <=> [$a['online'], $a['last_seen'] ?? 0, strtolower((string) $b['name'])]);

        return ApiResponse::success([
            'players' => array_slice($players, 0, self::MAX_PLAYERS),
            'total' => count($players),
            'banned_ips' => array_values(array_map(static fn (array $entry): array => [
                'ip' => (string) ($entry['ip'] ?? ''),
                'reason' => is_string($entry['reason'] ?? null) ? $entry['reason'] : null,
            ], $ipBans)),
            'whitelist' => ($properties['white-list'] ?? '') === 'true',
            'running' => $running,
            'online' => (int) ($status['player_count'] ?? 0),
            'max_players' => (int) ($status['max_players'] ?? 0) ?: (int) ($properties['max-players'] ?? 0),
            // Proxies keep no players; they are on the servers behind it.
            'proxy' => !in_array('server.properties', $root, true) && (in_array('velocity.toml', $root, true) || in_array('config.yml', $root, true)),
        ]);
    }

    /** Inventory, position, statistics and advancements from the last save of the world. */
    public function details(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, self::TOOL, SubuserPermissions::FILE_READ, SubuserPermissions::FILE_READ_CONTENT);
        if ($server instanceof Response) {
            return $server;
        }
        $uuid = strtolower(self::text($request, 'uuid', 36));
        if (preg_match(self::UUID, $uuid) !== 1) {
            return ApiResponse::error('Enter a valid player name', 'PLAYER_INVALID', 400);
        }

        try {
            $wings = $this->wings($server);
            $world = self::text($request, 'world', 255);
            $main = self::mainWorld($this->serverProperties($wings, $request, $server));
            $world = MinecraftTools::worldName($world !== '' ? $world : $main) ?? $main;
            $worlds = array_values(array_filter(
                array_column($this->worlds($wings, $request, $server), 'name'),
                fn (string $name): bool => $name === $main || isset($this->playerFiles($wings, $request, $server, $name)[$uuid]),
            ));

            $file = $this->firstText($wings, $request, $server, [
                '/' . $world . '/players/data/' . $uuid . '.dat',
                '/' . $world . '/playerdata/' . $uuid . '.dat',
            ]);
            $stats = $this->firstText($wings, $request, $server, [
                '/' . $world . '/players/stats/' . $uuid . '.json',
                '/' . $world . '/stats/' . $uuid . '.json',
            ]);
            $advancements = $this->firstText($wings, $request, $server, [
                '/' . $world . '/players/advancements/' . $uuid . '.json',
                '/' . $world . '/advancements/' . $uuid . '.json',
            ]);
            $decode = static fn (?string $json): array => is_array($value = json_decode($json ?? '', true)) ? $value : [];

            return ApiResponse::success([
                'world' => $world,
                'worlds' => $worlds,
                'data' => $file === null ? null : PlayerData::summary(NbtReader::read($file)),
                'statistics' => $stats === null ? null : PlayerData::statistics($decode($stats)),
                'advancements' => PlayerData::advancements($decode($advancements)),
            ]);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not read the data of this player', 'PLAYER_DATA_FAILED');
        }
    }

    public function action(Request $request, string $uuidShort): Response
    {
        $server = $this->toolServer($request, $uuidShort, self::TOOL, SubuserPermissions::FILE_READ, SubuserPermissions::FILE_READ_CONTENT);
        if ($server instanceof Response) {
            return $server;
        }
        $body = json_decode($request->getContent(), true);
        $action = self::field($body, 'action', 30);
        $name = self::field($body, 'name', 17);
        $ip = self::field($body, 'ip', 45);
        // Control characters would start a second console command.
        $text = trim(preg_replace('/[\x00-\x1f\x7f\x{2028}\x{2029}]+/u', ' ', self::field($body, 'text', 200)) ?? '');
        if (!in_array($action, [...self::OFFLINE, ...self::LIVE], true)) {
            return ApiResponse::error('Unknown action', 'PLAYER_ACTION_INVALID', 400);
        }
        if (in_array($action, ['ban-ip', 'pardon-ip'], true)) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                return ApiResponse::error('Enter a valid IP address', 'PLAYER_IP_INVALID', 400);
            }
        } elseif (!in_array($action, ['whitelist-on', 'whitelist-off'], true) && preg_match(self::NAME, $name) !== 1) {
            return ApiResponse::error('Enter a valid player name', 'PLAYER_INVALID', 400);
        }
        $command = self::command($action, $name, $ip, $text);
        if ($command === null) {
            return ApiResponse::error('Something is missing for this action', 'PLAYER_ACTION_INCOMPLETE', 400);
        }

        $running = self::isRunning($server);
        if (!$running && !in_array($action, self::OFFLINE, true)) {
            return ApiResponse::error('The server must be running for this', 'PLAYER_SERVER_OFFLINE', 409);
        }
        $denied = $this->checkPermission($request, $server, $running ? SubuserPermissions::CONTROL_CONSOLE : SubuserPermissions::FILE_UPDATE);
        if ($denied !== null) {
            return $denied;
        }

        try {
            $wings = $this->wings($server);
            if ($running) {
                $sent = $wings->getServer()->sendCommand($server['uuid'], $command);
                if (!$sent->isSuccessful()) {
                    throw new \RuntimeException($sent->getError());
                }
            } else {
                $changed = $this->changeFiles($wings, $request, $server, $action, $name, $ip, $text);
                if ($changed !== null) {
                    return $changed;
                }
            }
        } catch (\Throwable $e) {
            return $this->failed($e, 'Could not do this', 'PLAYER_ACTION_FAILED');
        }
        $this->record($request, $server, 'minecraft_player_action', array_filter(['action' => $action, 'player' => $name, 'ip' => $ip, 'text' => $text]));

        return ApiResponse::success(['live' => $running]);
    }

    /** Console command of an action, or null when $text does not fit. */
    public static function command(string $action, string $name, string $ip, string $text): ?string
    {
        $with = static fn (string $command): string => rtrim($command . ' ' . $text);

        return match ($action) {
            'op', 'deop', 'pardon' => $action . ' ' . $name,
            'whitelist-add' => 'whitelist add ' . $name,
            'whitelist-remove' => 'whitelist remove ' . $name,
            'whitelist-on', 'whitelist-off' => 'whitelist ' . substr($action, 10),
            'ban', 'kick' => $with($action . ' ' . $name),
            'ban-ip' => $with('ban-ip ' . $ip),
            'pardon-ip' => 'pardon-ip ' . $ip,
            'message' => $text === '' ? null : 'tell ' . $name . ' ' . $text,
            'gamemode' => in_array($text, self::GAMEMODES, true) ? 'gamemode ' . $text . ' ' . $name : null,
            // To another player or to coordinates.
            'teleport' => preg_match(self::NAME, $text) === 1 || preg_match('/^-?\d{1,8}(\.\d{1,3})?( -?\d{1,8}(\.\d{1,3})?){2}$/', $text) === 1 ? 'tp ' . $name . ' ' . $text : null,
            default => null,
        };
    }

    /** The same as the command does, written to the files of a stopped server. */
    private function changeFiles(Wings $wings, Request $request, array $server, string $action, string $name, string $ip, string $text): ?Response
    {
        $file = match ($action) {
            'op', 'deop' => 'ops.json',
            'whitelist-add', 'whitelist-remove' => 'whitelist.json',
            'ban', 'pardon' => 'banned-players.json',
            'ban-ip', 'pardon-ip' => 'banned-ips.json',
            default => 'server.properties',
        };
        if ($this->userIgnoredFiles($request, $server)->matches('/' . $file)) {
            return $this->ignoredFilesDenied();
        }
        $exists = in_array($file, array_column($this->root($wings, $request, $server), 'name'), true);

        if ($file === 'server.properties') {
            $content = $exists ? $this->readText($wings, $request, $server, '/' . $file) : '';
            if ($content === null) {
                throw new \RuntimeException('Could not read server.properties');
            }
            $this->write($wings, $server, $file, MinecraftTools::withProperties($content, ['white-list' => $action === 'whitelist-on' ? 'true' : 'false']));

            return null;
        }

        $entries = $exists ? $this->readList($wings, $request, $server, $file, true) : [];
        $matches = static fn (array $entry): bool => $ip !== '' && str_ends_with($action, '-ip')
            ? ($entry['ip'] ?? '') === $ip
            : strcasecmp((string) ($entry['name'] ?? ''), $name) === 0;
        $old = array_values(array_filter($entries, $matches))[0] ?? null;
        $entries = array_values(array_filter($entries, static fn (array $entry): bool => !$matches($entry)));

        if (in_array($action, ['op', 'whitelist-add', 'ban', 'ban-ip'], true)) {
            $ban = ['created' => gmdate('Y-m-d H:i:s') . ' +0000', 'source' => 'Panel', 'expires' => 'forever', 'reason' => $text !== '' ? $text : 'Banned by an operator.'];
            if ($action === 'ban-ip') {
                $entries[] = ['ip' => $ip] + $ban;
            } else {
                $player = $old ?? $this->profile($wings, $request, $server, $name);
                if ($player === null) {
                    return ApiResponse::error('There is no Minecraft account with this name', 'PLAYER_NOT_FOUND', 404);
                }
                $player = ['uuid' => $player['uuid'], 'name' => $player['name']];
                $entries[] = $player + match ($action) {
                    'op' => ['level' => (int) ($old['level'] ?? 4), 'bypassesPlayerLimit' => (bool) ($old['bypassesPlayerLimit'] ?? false)],
                    'ban' => $ban,
                    default => [],
                };
            }
        }
        $this->write($wings, $server, $file, json_encode($entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return null;
    }

    /** @return array{uuid: string, name: string}|null */
    private function profile(Wings $wings, Request $request, array $server, string $name): ?array
    {
        $cached = json_decode($this->readText($wings, $request, $server, '/usercache.json') ?? '', true);
        foreach (is_array($cached) ? $cached : [] as $entry) {
            if (is_array($entry) && strcasecmp((string) ($entry['name'] ?? ''), $name) === 0 && preg_match(self::UUID, (string) ($entry['uuid'] ?? '')) === 1) {
                return ['uuid' => $entry['uuid'], 'name' => $entry['name']];
            }
        }
        if (($this->serverProperties($wings, $request, $server)['online-mode'] ?? 'true') === 'false') {
            return ['uuid' => PlayerData::offlineUuid($name), 'name' => $name];
        }
        if (!ctype_alnum(str_replace('_', '', $name))) {
            // Bedrock names are only known once they joined.
            return null;
        }
        $response = (new Client(['timeout' => 10, 'http_errors' => false]))->get('https://api.minecraftservices.com/minecraft/profile/lookup/name/' . rawurlencode($name));
        if (in_array($response->getStatusCode(), [204, 404], true)) {
            return null;
        }
        $data = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !is_string($data['name'] ?? null) || preg_match('/^[0-9a-f]{32}$/', (string) ($data['id'] ?? '')) !== 1) {
            throw new \RuntimeException('The name lookup answered with ' . $response->getStatusCode());
        }

        return ['uuid' => PlayerData::dashed($data['id']), 'name' => $data['name']];
    }

    private function write(Wings $wings, array $server, string $file, string $content): void
    {
        $written = $wings->getServer()->writeFile($server['uuid'], '/' . $file, $content);
        if (!$written->isSuccessful()) {
            throw new \RuntimeException($written->getError());
        }
    }

    /** @return list<array> entries of a player list; $strict refuses to go on with a file that is broken */
    private function readList(Wings $wings, Request $request, array $server, string $file, bool $strict): array
    {
        $content = $this->readText($wings, $request, $server, '/' . $file);
        $list = json_decode($content ?? '', true);
        if ($strict && !is_array($list) && trim($content ?? '-') !== '') {
            throw new \RuntimeException($file . ' could not be read');
        }

        return array_values(array_filter(is_array($list) ? $list : [], 'is_array'));
    }

    private function root(Wings $wings, Request $request, array $server): array
    {
        return $this->directory($wings, $request, $server, '/') ?? throw new \RuntimeException('Could not list the server root');
    }

    /** @return array<string, ?int> UUID => time of the last save */
    private function playerFiles(Wings $wings, Request $request, array $server, string $world): array
    {
        $files = [];
        // Since 26.1 the folder is players/data.
        foreach (['playerdata', 'players/data'] as $folder) {
            foreach ($this->directory($wings, $request, $server, '/' . $world . '/' . $folder) ?? [] as $entry) {
                $uuid = strtolower(basename((string) ($entry['name'] ?? ''), '.dat'));
                if (str_ends_with((string) ($entry['name'] ?? ''), '.dat') && preg_match(self::UUID, $uuid) === 1) {
                    $modified = $entry['modified'] ?? $entry['modified_at'] ?? null;
                    $files[$uuid] = is_numeric($modified) ? (int) $modified : (is_string($modified) ? (strtotime($modified) ?: null) : null);
                }
            }
        }

        return $files;
    }

    private function firstText(Wings $wings, Request $request, array $server, array $paths): ?string
    {
        foreach ($paths as $path) {
            $content = $this->readText($wings, $request, $server, $path);
            if ($content !== null && $content !== '') {
                return $content;
            }
        }

        return null;
    }

    private static function mainWorld(array $properties): string
    {
        return MinecraftTools::worldName($properties['level-name'] ?? null) ?? 'world';
    }

    private static function isRunning(array $server): bool
    {
        return ($server['status'] ?? '') === 'running';
    }
}
