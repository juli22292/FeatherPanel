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
use App\Cli\CommandBuilder;
use App\Services\License\PanelLicense;
use App\Services\License\LicenseActivation;

/**
 * Activation from the server shell, for when nobody can activate in the panel.
 *
 *   php cli license                  show the installation ID and activation status
 *   php cli license activate <key>   activate with a key
 *   php cli license deactivate       remove the stored key (locks the panel)
 *   php cli license refresh          fetch the revocation list from GitHub now
 */
class License extends App implements CommandBuilder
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

        $action = strtolower((string) ($args[1] ?? 'status'));
        try {
            switch ($action) {
                case 'activate':
                    $key = trim((string) ($args[2] ?? ''));
                    if ($key === '') {
                        $cli->send('&cUsage: php cli license activate <key>');
                        exit(1);
                    }
                    $result = LicenseActivation::activate($key);
                    if (!$result['valid']) {
                        $cli->send('&cThe key was not accepted: ' . self::reason($result['reason']));
                        exit(1);
                    }
                    $cli->send('&aThe panel is activated.');
                    self::printStatus($cli);
                    break;
                case 'deactivate':
                    PanelLicense::deactivate();
                    $cli->send('&eThe stored key was removed. The panel stays locked until a new key is entered.');
                    break;
                case 'refresh':
                    $cli->send(PanelLicense::refreshRevocations() ? '&aThe revocation list was refreshed.' : '&cThe revocation list could not be fetched; the last list is kept.');
                    self::printStatus($cli);
                    break;
                case 'status':
                    self::printStatus($cli);
                    break;
                default:
                    $cli->send('&cUnknown action. Use: status, activate <key>, deactivate, refresh');
                    exit(1);
            }
        } catch (\Throwable $e) {
            $cli->send('&cAn error occurred: ' . $e->getMessage());
            exit(1);
        }
    }

    public static function getDescription(): string
    {
        return 'Show the installation ID and activate the panel from the shell';
    }

    public static function getSubCommands(): array
    {
        return [
            'status' => 'Show the installation ID and activation status',
            'activate' => 'Activate the panel with a key',
            'deactivate' => 'Remove the stored key',
            'refresh' => 'Fetch the revocation list from GitHub now',
        ];
    }

    private static function printStatus(App $cli): void
    {
        $status = PanelLicense::status();
        $cli->send($cli->color1 . 'Installation ID: &f' . $status['installation_id']);
        if ($status['valid']) {
            $cli->send($cli->color1 . 'Status: &aactivated' . ($status['type'] === 'legacy' ? ' &e(shared legacy key, please replace it)' : ''));
        } else {
            $cli->send($cli->color1 . 'Status: &cnot activated &7(' . self::reason($status['reason']) . ')');
        }
        if ($status['key_id'] !== null) {
            $cli->send($cli->color1 . 'Key ID: &f' . $status['key_id']);
        }
        if ($status['label'] !== null) {
            $cli->send($cli->color1 . 'Issued to: &f' . $status['label']);
        }
        if ($status['expires_at'] !== null) {
            $cli->send($cli->color1 . 'Valid until: &f' . gmdate('Y-m-d', (int) $status['expires_at']));
        }
    }

    private static function reason(?string $reason): string
    {
        return match ($reason) {
            'missing' => 'no key entered',
            'other_installation' => 'the key was issued for another installation',
            'expired' => 'the key has expired',
            'revoked' => 'the key was revoked',
            'unreachable' => 'the panel of the provider did not answer, please try again later',
            default => 'the key is not valid',
        };
    }
}
