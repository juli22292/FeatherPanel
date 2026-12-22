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

use App\App;

class MinecraftInstalledPlugin
{
    private static string $table = 'featherpanel_mcplugin_installed';

    /**
     * Get installed plugins for a server.
     *
     * @param string $serverUuid Server UUID
     *
     * @return array Array of installed plugins
     */
    public static function getByServerUuid(string $serverUuid): array
    {
        try {
            $db = App::getInstance(true)->getDatabase()->getPdo();
            $stmt = $db->prepare('SELECT * FROM ' . self::$table . ' WHERE server_uuid = :server_uuid ORDER BY installed_at DESC');
            $stmt->execute(['server_uuid' => $serverUuid]);

            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to get installed plugins: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Get a specific installed plugin.
     *
     * @param int $id Plugin installation ID
     *
     * @return array|null Plugin data or null if not found
     */
    public static function getById(int $id): ?array
    {
        try {
            $db = App::getInstance(true)->getDatabase()->getPdo();
            $stmt = $db->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $id]);
            $result = $stmt->fetch(\PDO::FETCH_ASSOC);

            return $result ?: null;
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to get installed plugin by ID: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Create a new installed plugin record.
     *
     * @param string $serverUuid Server UUID
     * @param string $provider Plugin provider (modrinth, spigotmc, etc.)
     * @param string $pluginId Plugin ID from the provider
     * @param string $versionId Version ID from the provider
     * @param string $pluginName Plugin name
     * @param string $versionName Version name
     * @param string $filePath File path where plugin is installed
     *
     * @return int|null Inserted ID or null on failure
     */
    public static function create(
        string $serverUuid,
        string $provider,
        string $pluginId,
        string $versionId,
        string $pluginName,
        string $versionName,
        string $filePath,
    ): ?int {
        try {
            $db = App::getInstance(true)->getDatabase()->getPdo();
            $stmt = $db->prepare('
                INSERT INTO ' . self::$table . ' 
                (server_uuid, provider, plugin_id, version_id, plugin_name, version_name, file_path)
                VALUES (:server_uuid, :provider, :plugin_id, :version_id, :plugin_name, :version_name, :file_path)
            ');

            $stmt->execute([
                'server_uuid' => $serverUuid,
                'provider' => $provider,
                'plugin_id' => $pluginId,
                'version_id' => $versionId,
                'plugin_name' => $pluginName,
                'version_name' => $versionName,
                'file_path' => $filePath,
            ]);

            return (int) $db->lastInsertId();
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to create installed plugin record: ' . $e->getMessage());

            return null;
        }
    }

    /** Point a record at the version and file that are installed now. */
    public static function update(int $id, string $versionId, string $versionName, string $fileName, string $filePath): bool
    {
        try {
            $db = App::getInstance(true)->getDatabase()->getPdo();
            $stmt = $db->prepare('
                UPDATE ' . self::$table . '
                SET version_id = :version_id,
                    version_name = :version_name,
                    plugin_name = :plugin_name,
                    file_path = :file_path,
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = :id
            ');

            return $stmt->execute([
                'id' => $id,
                'version_id' => $versionId,
                'version_name' => $versionName,
                'plugin_name' => $fileName,
                'file_path' => $filePath,
            ]);
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to update installed plugin: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Delete an installed plugin record.
     *
     * @param int $id Plugin installation ID
     *
     * @return bool Success status
     */
    public static function delete(int $id): bool
    {
        try {
            $db = App::getInstance(true)->getDatabase()->getPdo();
            $stmt = $db->prepare('DELETE FROM ' . self::$table . ' WHERE id = :id');
            $stmt->execute(['id' => $id]);

            return true;
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to delete installed plugin: ' . $e->getMessage());

            return false;
        }
    }
}
