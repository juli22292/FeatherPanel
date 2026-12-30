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

use App\Chat\Database;

/**
 * Issuer mode: the panels that report to this panel (see LicenseReport for the other side).
 */
final class LicensePanels
{
    /** IP addresses are deleted this long after the last report from them. */
    public const IP_DAYS = 30;
    private const MAX_IPS = 20;
    /** Panels with the shared legacy key cannot prove who they are, so their number is limited. */
    private const MAX_LEGACY = 200;

    /**
     * Record a report and return the signed answer, or null when the report is not acceptable.
     *
     * @param array<string, mixed> $report
     */
    public static function receive(array $report, string $ip): ?string
    {
        $installation = $report['installation_id'] ?? null;
        $nonce = $report['nonce'] ?? null;
        $version = $report['version'] ?? null;
        $state = $report['state'] ?? null;
        if (!is_string($installation) || !PanelLicense::isInstallationId($installation)
            || !is_string($nonce) || preg_match('/^[0-9a-f]{32}$/D', $nonce) !== 1
            || !is_string($version) || preg_match('/^v\d{1,4}(?:\.\d{1,4}){2,3}$/D', $version) !== 1
            || !in_array($state, ['running', 'failed', 'official'], true)
            || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $known = self::find($installation);
        $key = $report['key'] ?? null;
        if (is_string($key)) {
            $license = PanelLicense::inspect($key, $installation);
            // An expired or revoked key still proves which panel this is.
            if ($license['type'] !== 'signed' || $license['reason'] === 'other_installation') {
                return null;
            }
        } else {
            $license = ['key_id' => PanelLicense::LEGACY_KEY_ID, 'label' => null, 'expires_at' => null, 'issued_at' => 0];
            if ($known === null ? self::legacyCount() >= self::MAX_LEGACY : $known['kid'] !== PanelLicense::LEGACY_KEY_ID) {
                return null;
            }
        }

        $issued = LicenseIssuer::find((string) $license['key_id']);
        if (($issued['deleted_at'] ?? null) !== null) {
            // A deleted license stays revoked, but its panel no longer appears in any list.
            return self::answer($installation, $nonce, $license, null);
        }

        $now = time();
        $seen = is_string($known['notice_id'] ?? null) && ($report['notice_seen'] ?? null) === $known['notice_id'];
        $pdo = Database::getPdoConnection();
        $pdo->prepare('INSERT INTO featherpanel_license_panels
                (installation_id, kid, label, expires_at, version, state, first_seen_at, last_seen_at)
            VALUES (:installation, :kid, :label, :expires, :version, :state, :now, :now2)
            ON DUPLICATE KEY UPDATE kid = VALUES(kid), label = VALUES(label), expires_at = VALUES(expires_at),
                version = VALUES(version), state = VALUES(state), last_seen_at = VALUES(last_seen_at)')
            ->execute([
                'installation' => $installation, 'kid' => $license['key_id'], 'label' => $license['label'],
                'expires' => $license['expires_at'], 'version' => $version, 'state' => $state, 'now' => $now, 'now2' => $now,
            ]);
        if ($seen) {
            $pdo->prepare('UPDATE featherpanel_license_panels SET notice_seen_at = COALESCE(notice_seen_at, ?) WHERE installation_id = ?')
                ->execute([$now, $installation]);
        }
        $pdo->prepare('INSERT INTO featherpanel_license_panel_ips (installation_id, ip, first_seen_at, last_seen_at) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE last_seen_at = VALUES(last_seen_at)')->execute([$installation, $ip, $now, $now]);
        self::pruneIps($installation);
        if ($state === 'official') {
            self::withdrawNotice($installation);
        }

        return self::answer($installation, $nonce, $license, self::find($installation));
    }

    /**
     * @param array<string, mixed> $license
     * @param array<string, mixed>|null $panel
     */
    private static function answer(string $installation, string $nonce, array $license, ?array $panel): ?string
    {
        return LicenseIssuer::sign(LicenseReport::ANSWER_PREFIX, [
            'v' => 1,
            'iid' => $installation,
            'nonce' => $nonce,
            'key' => self::newerKey($installation, (string) $license['key_id'], (int) $license['issued_at']),
            'revoked' => LicenseIssuer::isRevoked((string) $license['key_id']) ? $license['key_id'] : null,
            'notice' => $panel === null || $panel['notice_id'] === null ? null : [
                'id' => $panel['notice_id'], 'reason' => $panel['notice_reason'], 'at' => (int) $panel['notice_at'],
            ],
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        self::pruneIps();
        $pdo = Database::getPdoConnection();
        $ips = [];
        foreach ($pdo->query('SELECT * FROM featherpanel_license_panel_ips ORDER BY last_seen_at DESC')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $ips[$row['installation_id']][] = ['ip' => $row['ip'], 'first_seen_at' => (int) $row['first_seen_at'], 'last_seen_at' => (int) $row['last_seen_at']];
        }
        $panels = [];
        foreach ($pdo->query('SELECT * FROM featherpanel_license_panels ORDER BY last_seen_at DESC')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $panels[] = [
                'installation_id' => $row['installation_id'],
                'kid' => $row['kid'],
                'label' => $row['label'],
                'expires_at' => $row['expires_at'] === null ? null : (int) $row['expires_at'],
                'version' => $row['version'],
                'state' => $row['state'],
                'first_seen_at' => (int) $row['first_seen_at'],
                'last_seen_at' => (int) $row['last_seen_at'],
                'ips' => $ips[$row['installation_id']] ?? [],
                'notice' => $row['notice_id'] === null ? null : [
                    'reason' => $row['notice_reason'],
                    'at' => (int) $row['notice_at'],
                    'seen_at' => $row['notice_seen_at'] === null ? null : (int) $row['notice_seen_at'],
                ],
            ];
        }

        return $panels;
    }

    /** Delete everything known about a panel; its IP addresses go with it. */
    public static function forget(string $installation): void
    {
        Database::getPdoConnection()->prepare('DELETE FROM featherpanel_license_panels WHERE installation_id = ?')->execute([$installation]);
    }

    /** Suggest returning to the official FeatherPanel; the panel shows it after its next report. */
    public static function sendNotice(string $installation, string $reason): bool
    {
        $statement = Database::getPdoConnection()->prepare("UPDATE featherpanel_license_panels
            SET notice_id = ?, notice_reason = ?, notice_at = ?, notice_seen_at = NULL
            WHERE installation_id = ? AND state <> 'official'");
        $statement->execute([bin2hex(random_bytes(8)), mb_substr($reason, 0, 500), time(), $installation]);

        return $statement->rowCount() === 1;
    }

    public static function withdrawNotice(string $installation): bool
    {
        $statement = Database::getPdoConnection()->prepare('UPDATE featherpanel_license_panels
            SET notice_id = NULL, notice_reason = NULL, notice_at = NULL, notice_seen_at = NULL
            WHERE installation_id = ? AND notice_id IS NOT NULL');
        $statement->execute([$installation]);

        return $statement->rowCount() === 1;
    }

    /** The newest key issued for the installation when it replaces the reported one. */
    private static function newerKey(string $installation, string $kid, int $issuedAt): ?string
    {
        $candidate = null;
        foreach (LicenseIssuer::issued() as $entry) {
            if ($entry['installation_id'] !== $installation) {
                continue;
            }
            if ($entry['kid'] === $kid) {
                $candidate = null;
            } elseif ($entry['revoked_at'] === null && $entry['issued_at'] >= $issuedAt
                && ($entry['expires_at'] === null || $entry['expires_at'] > time())) {
                $candidate = $entry['kid'];
            }
        }

        return $candidate === null ? null : LicenseIssuer::keys()[$candidate]['key'] ?? null;
    }

    /** @return array<string, mixed>|null */
    private static function find(string $installation): ?array
    {
        $statement = Database::getPdoConnection()->prepare('SELECT * FROM featherpanel_license_panels WHERE installation_id = ?');
        $statement->execute([$installation]);

        return $statement->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    private static function legacyCount(): int
    {
        return (int) Database::getPdoConnection()->query("SELECT COUNT(*) FROM featherpanel_license_panels WHERE kid = 'legacy'")->fetchColumn();
    }

    private static function pruneIps(?string $installation = null): void
    {
        $pdo = Database::getPdoConnection();
        $pdo->prepare('DELETE FROM featherpanel_license_panel_ips WHERE last_seen_at < ?')->execute([time() - self::IP_DAYS * 86400]);
        if ($installation !== null) {
            $pdo->prepare('DELETE FROM featherpanel_license_panel_ips WHERE installation_id = ? AND ip NOT IN (
                SELECT ip FROM (SELECT ip FROM featherpanel_license_panel_ips WHERE installation_id = ? ORDER BY last_seen_at DESC LIMIT '
                . self::MAX_IPS . ') AS recent)')->execute([$installation, $installation]);
        }
    }
}
