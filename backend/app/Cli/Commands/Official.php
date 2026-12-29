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
use App\Chat\Database;
use App\Cli\CommandBuilder;
use App\Services\License\LicenseIssuer;
use App\Services\License\LicenseReport;
use App\Services\Updates\OfficialReset;

/**
 * Used by the host updater (deploy/fork-updater/updater.py) to move this panel to the official FeatherPanel.
 *
 *   php cli official check            print what the updater has to know as JSON
 *   php cli official reset --confirm  remove everything this fork added to the database
 */
class Official extends App implements CommandBuilder
{
    public static function execute(array $args): void
    {
        $cli = App::getInstance();
        if (!file_exists(__DIR__ . '/../../../storage/config/.env')) {
            $cli->send('&cThe .env file does not exist. Please create one before running this command');
            exit(1);
        }
        $app = new \App\App(false, false, true);
        $app->loadEnv();

        try {
            switch ($args[1] ?? '') {
                case 'check':
                    echo json_encode([
                        'version' => APP_VERSION,
                        'upstream' => OfficialReset::UPSTREAM_VERSION,
                        'issuer' => LicenseIssuer::isEnabled(),
                        'report' => LicenseReport::prepare('official'),
                    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";

                    return;
                case 'reset':
                    if (($args[2] ?? '') !== '--confirm') {
                        $cli->send('&cThis removes the activation, all reverse proxies and all other data of this fork. The host updater runs it after a backup. Add --confirm to run it by hand.');
                        exit(1);
                    }
                    (new OfficialReset(Database::getPdoConnection(), APP_ADDONS_DIR))->reset();
                    $cli->send('&aThe database matches the official FeatherPanel ' . OfficialReset::UPSTREAM_VERSION . ' again.');

                    return;
                default:
                    $cli->send('&cUse: check, reset --confirm');
                    exit(1);
            }
        } catch (\Throwable $e) {
            $cli->send('&cAn error occurred: ' . $e->getMessage());
            exit(1);
        }
    }

    public static function getDescription(): string
    {
        return 'Prepare the move to the official FeatherPanel (used by the host updater)';
    }

    public static function getSubCommands(): array
    {
        return [
            'check' => 'Print version and base release as JSON',
            'reset' => 'Remove everything this fork added to the database',
        ];
    }
}
