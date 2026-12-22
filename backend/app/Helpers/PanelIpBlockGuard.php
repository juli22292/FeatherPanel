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

namespace App\Helpers;

use App\App;
use App\Chat\User;
use App\Permissions;
use App\Chat\BlockedIp;
use App\CloudFlare\CloudFlareRealIP;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps admin-banned IPs out of the panel: every API request (sign-in, open
 * sessions and API keys included) is refused, not only new registrations.
 */
class PanelIpBlockGuard
{
    public const ERROR_CODE = 'IP_BANNED';

    /**
     * Paths a ban never touches: daemon callbacks, provider webhooks and probes
     * (infrastructure, not visitors), plus the public settings and translations
     * the frontend needs to show the "banned" screen.
     *
     * @var list<string>
     */
    private const EXEMPT_PREFIXES = [
        '/api/remote',
        '/api/quilld-remote',
        '/api/webhooks',
        '/api/health',
        '/api/selftest',
        '/api/system',
        '/api/manifest.webmanifest',
    ];

    public static function isExemptPath(string $path): bool
    {
        if (!str_starts_with($path, '/api/')) {
            return true;
        }
        foreach (self::EXEMPT_PREFIXES as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Refuse a request from a banned IP; null when it may proceed.
     */
    public static function check(Request $request): ?Response
    {
        if (self::isExemptPath($request->getPathInfo())) {
            return null;
        }

        try {
            $block = self::findBlock();
            if ($block === null || self::isBanManager($request)) {
                return null;
            }
        } catch (\Throwable $e) {
            // A broken ban list must not take the whole panel down.
            App::getInstance(true)->getLogger()->error('IP ban check failed: ' . $e->getMessage());

            return null;
        }

        return ApiResponse::error('Your IP address is banned from this panel', self::ERROR_CODE, 403, [
            'expires_at' => $block['expires_at'],
            'reason' => $block['reason'],
        ]);
    }

    /**
     * @return array{id: int|string, ip: string, reason: ?string, expires_at: ?string}|null
     */
    public static function findBlock(?string $ip = null): ?array
    {
        $ip = trim((string) ($ip ?? CloudFlareRealIP::getRealIP()));
        if ($ip === '') {
            return null;
        }

        $row = BlockedIp::findActiveMatch($ip);
        if ($row === null) {
            return null;
        }

        return [
            'id' => $row['id'],
            'ip' => (string) $row['ip'],
            'reason' => isset($row['reason']) && $row['reason'] !== '' ? (string) $row['reason'] : null,
            'expires_at' => isset($row['expires_at']) && $row['expires_at'] !== '' ? (string) $row['expires_at'] : null,
        ];
    }

    public static function isBlocked(?string $ip = null): bool
    {
        return self::findBlock($ip) !== null;
    }

    /**
     * Return a 403 response when the IP is banned; otherwise null.
     */
    public static function assertRegistrationAllowed(?string $ip = null): ?Response
    {
        $block = self::findBlock($ip);
        if ($block === null) {
            return null;
        }

        return ApiResponse::error(self::deniedMessage($block['reason']), self::ERROR_CODE, 403, [
            'blocked_ip' => $block['ip'],
            'expires_at' => $block['expires_at'],
            'reason' => $block['reason'],
        ]);
    }

    /**
     * Human-readable registration denial (pure; no DB).
     */
    public static function deniedMessage(?string $reason): string
    {
        $message = 'Registration is not allowed from this IP address';
        $reason = $reason !== null ? trim($reason) : '';
        if ($reason !== '') {
            $message .= ': ' . $reason;
        }

        return $message;
    }

    /**
     * Administrators who can remove bans keep their open session, so a range that
     * covers their own address can still be corrected in the panel.
     */
    private static function isBanManager(Request $request): bool
    {
        $token = $request->cookies->get('remember_token');
        if (!is_string($token) || $token === '') {
            return false;
        }
        $user = User::getUserByRememberToken($token);
        if ($user === null || ($user['banned'] ?? 'false') === 'true' || ($user['deleted'] ?? 'false') === 'true') {
            return false;
        }

        return PermissionHelper::hasPermission((string) $user['uuid'], Permissions::ADMIN_BLOCKED_IPS_DELETE);
    }
}
