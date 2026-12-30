<?php


declare(strict_types=1);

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

namespace App\Services\License;

use App\App;
use App\Config\ConfigInterface;
use App\Services\Updates\ForkUpdater;

/**
 * The hourly report of this panel to the panel its activation key was issued from.
 *
 * It sends the installation ID, the activation key and the installed version; the other
 * side also sees the IP address. The answer is signed with the license key and bound to
 * this report. It can carry a renewed key, the revocation of the current key and a notice
 * that suggests returning to the official FeatherPanel. An administrator decides about
 * that; nothing in the answer can start it. An unreachable or wrong answer changes nothing.
 */
final class LicenseReport
{
    public const PATH = '/api/system/license-report';
    public const ANSWER_PREFIX = 'FPR1';
    private const MAX_ANSWER = 16384;

    /** Returns false when there is an address to report to but no valid answer came back. */
    public static function send(): bool
    {
        $report = self::prepare(self::hasFailedSwitch() ? 'failed' : 'running');
        if ($report === null) {
            return true;
        }
        [$code, $answer] = self::post($report['url'], $report['body']);
        $token = $answer['data']['answer'] ?? null;

        return $code === 200 && is_string($token) && self::accept($token, $report['body']['installation_id'], $report['body']['nonce']);
    }

    /**
     * Send JSON to the provider's panel. The status is 0 when there was no usable answer.
     *
     * @param array<string, mixed> $body
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public static function post(string $url, array $body): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return [0, []];
        }
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => 'ServerPanel-License',
        ]);
        $response = curl_exec($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        $answer = is_string($response) && strlen($response) <= self::MAX_ANSWER ? json_decode($response, true) : null;

        return is_array($answer) ? [$code, $answer] : [0, []];
    }

    /**
     * Address and content of a report, or null when there is nothing to report or nobody to report to.
     *
     * @return array{url: string, body: array<string, mixed>}|null
     */
    public static function prepare(string $state): ?array
    {
        $url = trim((string) App::getInstance(true)->getConfig()->getSetting(ConfigInterface::PANEL_LICENSE_REPORT_URL, ''));
        $status = PanelLicense::status();
        if ($url === '' || !in_array($status['type'], ['signed', 'legacy'], true)) {
            return null;
        }

        return [
            'url' => $url . self::PATH,
            'body' => [
                'installation_id' => $status['installation_id'],
                // The shared legacy key would work on any panel, so it never leaves this one.
                'key' => $status['type'] === 'signed' ? PanelLicense::storedKey() : null,
                'version' => APP_VERSION,
                'state' => $state,
                'notice_seen' => self::notice()['id'] ?? null,
                'nonce' => bin2hex(random_bytes(16)),
            ],
        ];
    }

    public static function accept(string $token, string $installation, string $nonce): bool
    {
        $answer = PanelLicense::verifySigned($token, self::ANSWER_PREFIX);
        if ($answer === null || ($answer['iid'] ?? null) !== $installation || ($answer['nonce'] ?? null) !== $nonce) {
            return false;
        }

        if (is_string($answer['key'] ?? null) && $answer['key'] !== PanelLicense::storedKey()) {
            PanelLicense::store($answer['key']);
        }
        $notice = $answer['notice'] ?? null;
        App::getInstance(true)->getConfig()->setSetting(ConfigInterface::PANEL_LICENSE_CONTROL, (string) json_encode([
            'answered_at' => time(),
            'revoked' => is_string($answer['revoked'] ?? null) ? $answer['revoked'] : null,
            'notice' => is_array($notice) && is_string($notice['id'] ?? null) && is_string($notice['reason'] ?? null) && is_int($notice['at'] ?? null)
                ? ['id' => $notice['id'], 'reason' => $notice['reason'], 'at' => $notice['at']]
                : null,
        ]));
        PanelLicense::resetCache();

        return true;
    }

    /**
     * The notice of the panel owner that suggests returning to the official FeatherPanel.
     *
     * @return array{id: string, reason: string, at: int}|null
     */
    public static function notice(): ?array
    {
        return self::control()['notice'] ?? null;
    }

    /** @return list<string> */
    public static function revokedKeyIds(): array
    {
        $kid = self::control()['revoked'] ?? null;

        return is_string($kid) && preg_match('/^(?:[0-9a-f]{16}|legacy)$/D', $kid) === 1 ? [$kid] : [];
    }

    /** @return array<string, mixed> */
    private static function control(): array
    {
        $data = json_decode((string) App::getInstance(true)->getConfig()->getSetting(ConfigInterface::PANEL_LICENSE_CONTROL, ''), true);

        return is_array($data) ? $data : [];
    }

    private static function hasFailedSwitch(): bool
    {
        [$status, $response] = ForkUpdater::call('/history');
        $latest = $status === 200 ? ($response['data']['entries'][0] ?? null) : null;

        return is_array($latest) && ($latest['action'] ?? null) === 'official' && ($latest['result'] ?? null) === 'failed';
    }
}
