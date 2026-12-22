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

namespace App\Chat;

/** Server versions and modpacks installed through the built-in Minecraft tools. */
final class MinecraftInstall
{
    public const VERSION = 'version';
    public const MODPACK = 'modpack';

    /** The daemon asks for the script right after the reinstall request; later ones are ordinary reinstalls. */
    private const CLAIM_MINUTES = 5;
    /** After this time without an answer from the daemon a job counts as failed. */
    private const LOST_AFTER_MINUTES = 90;

    private static string $table = 'featherpanel_minecraft_installs';

    /** @param array<string, mixed> $data column => value; arrays are stored as JSON */
    public static function create(array $data): int
    {
        $data = self::encode($data);
        $columns = array_keys($data);
        $pdo = Database::getPdoConnection();
        $pdo->prepare('INSERT INTO ' . self::$table . ' (`' . implode('`, `', $columns) . '`) VALUES (:' . implode(', :', $columns) . ')')->execute($data);

        return (int) $pdo->lastInsertId();
    }

    /** @param array<string, mixed> $data column => value; arrays are stored as JSON */
    public static function update(int $id, array $data): void
    {
        $set = implode(', ', array_map(static fn (string $column): string => "`$column` = :$column", array_keys($data)));
        Database::getPdoConnection()->prepare('UPDATE ' . self::$table . ' SET ' . $set . ' WHERE id = :id')->execute([...self::encode($data), 'id' => $id]);
    }

    /** @return list<array> newest first */
    public static function history(int $serverId, string $kind, int $limit = 25): array
    {
        return self::fetch('server_id = :server AND kind = :kind ORDER BY id DESC LIMIT ' . $limit, ['server' => $serverId, 'kind' => $kind]);
    }

    public static function find(int $serverId, int $id): ?array
    {
        return self::fetch('server_id = :server AND id = :id', ['server' => $serverId, 'id' => $id])[0] ?? null;
    }

    public static function latestInstalled(int $serverId, ?string $kind = null): ?array
    {
        return self::fetch(
            "server_id = :server AND status = 'installed'" . ($kind === null ? '' : ' AND kind = :kind') . ' ORDER BY id DESC LIMIT 1',
            array_filter(['server' => $serverId, 'kind' => $kind], static fn ($value): bool => $value !== null),
        )[0] ?? null;
    }

    /**
     * Server software the tools installed last. Servers without such an installation, or with an own jar, are left out.
     *
     * @param list<int|string> $serverIds
     *
     * @return array<int, string> server id => software
     */
    public static function installedLoaders(array $serverIds): array
    {
        $serverIds = array_values(array_unique(array_map(intval(...), $serverIds)));
        if ($serverIds === []) {
            return [];
        }
        $statement = Database::getPdoConnection()->prepare(
            'SELECT server_id, loader FROM ' . self::$table . ' WHERE id IN (SELECT MAX(id) FROM ' . self::$table
            . " WHERE status = 'installed' AND server_id IN (" . implode(',', array_fill(0, count($serverIds), '?')) . ") GROUP BY server_id) AND loader IS NOT NULL AND loader <> ''"
        );
        $statement->execute($serverIds);

        return array_column($statement->fetchAll(\PDO::FETCH_ASSOC), 'loader', 'server_id');
    }

    /** The job of a server that is waiting, running or whose result was not read yet. */
    public static function active(int $serverId): ?array
    {
        $job = self::fetch("server_id = :server AND status IN ('pending', 'installing', 'finished') ORDER BY id DESC LIMIT 1", ['server' => $serverId], ', TIMESTAMPDIFF(MINUTE, updated_at, CURRENT_TIMESTAMP) AS idle_minutes')[0] ?? null;
        if ($job !== null && $job['status'] !== 'finished' && (int) $job['idle_minutes'] >= ($job['status'] === 'pending' ? self::CLAIM_MINUTES : self::LOST_AFTER_MINUTES)) {
            self::update((int) $job['id'], ['status' => 'failed', 'error' => 'The node did not report a result', 'plan' => null]);

            return null;
        }

        return $job;
    }

    /**
     * Install container for the daemon, when a tool asked for this installation.
     *
     * @return array{container_image: string, entrypoint: string, script: string}|null
     */
    public static function claim(int $serverId): ?array
    {
        $job = self::fetch(
            "server_id = :server AND status IN ('pending', 'installing') AND created_at > CURRENT_TIMESTAMP - INTERVAL " . self::CLAIM_MINUTES . ' MINUTE ORDER BY id DESC LIMIT 1',
            ['server' => $serverId],
        )[0] ?? null;
        if ($job === null || !is_array($job['plan'])) {
            return null;
        }
        self::update((int) $job['id'], ['status' => 'installing']);

        return $job['plan'];
    }

    /** The daemon reported the end of an installation. Returns whether it belonged to a tool. */
    public static function finish(int $serverId): bool
    {
        $statement = Database::getPdoConnection()->prepare(
            'UPDATE ' . self::$table . " SET status = 'finished', plan = NULL WHERE server_id = :server AND status = 'installing'"
        );
        $statement->execute(['server' => $serverId]);

        return $statement->rowCount() > 0;
    }

    /** The server was reinstalled from its spell: what the tools installed is gone. */
    public static function supersede(int $serverId): void
    {
        Database::getPdoConnection()->prepare('UPDATE ' . self::$table . " SET status = 'replaced' WHERE server_id = :server AND status = 'installed'")->execute(['server' => $serverId]);
    }

    /** @return list<array> */
    private static function fetch(string $where, array $params, string $extra = ''): array
    {
        $statement = Database::getPdoConnection()->prepare('SELECT *' . $extra . ' FROM ' . self::$table . ' WHERE ' . $where);
        $statement->execute($params);

        return array_map(static function (array $row): array {
            foreach (['plan', 'files', 'skipped'] as $column) {
                $row[$column] = $row[$column] === null ? null : json_decode($row[$column], true);
            }

            return $row;
        }, $statement->fetchAll(\PDO::FETCH_ASSOC));
    }

    private static function encode(array $data): array
    {
        foreach ($data as $column => $value) {
            if (is_array($value)) {
                $data[$column] = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            } elseif (is_string($value) && in_array($column, ['name', 'version_name', 'version_id'], true)) {
                $data[$column] = mb_substr($value, 0, 255);
            } elseif (is_string($value) && $column === 'error') {
                $data[$column] = mb_substr($value, 0, 500);
            }
        }

        return $data;
    }
}
