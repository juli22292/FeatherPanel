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

namespace App\Cli\Commands;

use App\Cli\App;
use App\Chat\BlockedIp;
use App\Cli\CommandBuilder;

/**
 * Lift a panel IP ban from the server shell, for an administrator who locked themselves out.
 *
 *   php cli unbanip          list the active bans
 *   php cli unbanip <ip>     remove every ban that covers this IP (or this exact CIDR rule)
 */
class Unbanip extends App implements CommandBuilder
{
    public static function execute(array $args): void
    {
        $cli = App::getInstance();
        if (!file_exists(__DIR__ . '/../../../storage/config/.env')) {
            $cli->send('&cThe .env file does not exist. Please create one before running this command');
            exit;
        }

        $app = new \App\App(false, false, true);
        $app->loadEnv();

        try {
            $rows = BlockedIp::getActiveRows();
            $input = trim((string) ($args[1] ?? ''));
            if ($input === '') {
                if ($rows === []) {
                    $cli->send('&aNo IP is banned.');
                }
                foreach ($rows as $row) {
                    $cli->send('&f' . $row['ip'] . ' &7(' . ($row['expires_at'] ?? 'permanent') . ')');
                }

                return;
            }

            $ip = BlockedIp::normalizeIpInput($input);
            if ($ip === null) {
                $cli->send('&cInvalid IP address or CIDR.');
                exit(1);
            }

            $removed = 0;
            foreach ($rows as $row) {
                if (($row['ip'] === $ip || BlockedIp::rowMatchesClient($row, $ip)) && BlockedIp::deleteById((int) $row['id'])) {
                    $cli->send('&aRemoved the ban for &f' . $row['ip']);
                    ++$removed;
                }
            }
            if ($removed === 0) {
                $cli->send('&eNo active ban covers ' . $ip . '.');
            }
        } catch (\Throwable $e) {
            $cli->send('&cAn error occurred: ' . $e->getMessage());
            exit(1);
        }
    }

    public static function getDescription(): string
    {
        return 'List panel IP bans or remove the bans that cover an IP';
    }

    public static function getSubCommands(): array
    {
        return [];
    }
}
