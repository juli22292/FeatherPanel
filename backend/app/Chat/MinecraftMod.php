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

/** Mods installed through the built-in Minecraft Mod Manager. */
final class MinecraftMod
{
    private static string $table = 'featherpanel_minecraft_mods';

    /** @return array<string, array> file name => record */
    public static function forServer(int $serverId): array
    {
        $statement = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$table . ' WHERE server_id = :server');
        $statement->execute(['server' => $serverId]);

        return array_column($statement->fetchAll(\PDO::FETCH_ASSOC), null, 'file');
    }

    public static function save(int $serverId, array $mod): void
    {
        $values = ['server_id' => $serverId];
        foreach (['source', 'project_id', 'version_id', 'name', 'version_name', 'file'] as $column) {
            $values[$column] = mb_substr((string) $mod[$column], 0, $column === 'source' ? 50 : 255);
        }
        Database::getPdoConnection()->prepare(
            'REPLACE INTO ' . self::$table . ' (server_id, source, project_id, version_id, name, version_name, file)'
            . ' VALUES (:server_id, :source, :project_id, :version_id, :name, :version_name, :file)'
        )->execute($values);
    }

    /** @param string[] $files */
    public static function forget(int $serverId, array $files): void
    {
        $statement = Database::getPdoConnection()->prepare('DELETE FROM ' . self::$table . ' WHERE server_id = :server AND file = :file');
        foreach ($files as $file) {
            $statement->execute(['server' => $serverId, 'file' => $file]);
        }
    }
}
