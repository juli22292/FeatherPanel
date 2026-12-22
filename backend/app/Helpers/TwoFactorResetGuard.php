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

/**
 * Attempt limits for resetting a password with an authenticator code.
 *
 * Here the 6-digit code is the only proof of identity, so the limits are
 * stricter than at login. They are keyed by the submitted email address and
 * counted whether or not an account exists, so being locked out reveals
 * nothing about the address. The counters are separate from the login 2FA
 * lockout: guessing here must never lock the owner out of signing in.
 */
class TwoFactorResetGuard
{
    /** Attempts allowed per address in the short window. */
    public const SHORT_ATTEMPTS = 5;
    public const SHORT_WINDOW_SECONDS = 900;
    /** Attempts allowed per address per day; keeps slow, distributed guessing hopeless. */
    public const DAILY_ATTEMPTS = 10;
    public const DAILY_WINDOW_SECONDS = 86400;

    /**
     * Count one attempt before the code is checked, so parallel requests cannot
     * slip past the limit. Fails closed when no counter store is usable.
     *
     * @return int 0 when the code may be checked, otherwise seconds to wait
     */
    public static function reserve(string $email): int
    {
        $short = SecurityStore::hit(self::key('short', $email), self::SHORT_WINDOW_SECONDS);
        if ($short['count'] <= 0 || $short['count'] > self::SHORT_ATTEMPTS) {
            return max(1, $short['ttl']);
        }
        $daily = SecurityStore::hit(self::key('daily', $email), self::DAILY_WINDOW_SECONDS);
        if ($daily['count'] <= 0 || $daily['count'] > self::DAILY_ATTEMPTS) {
            return max(1, $daily['ttl']);
        }

        return 0;
    }

    /** Forget the attempts after a correct code. */
    public static function clear(string $email): void
    {
        SecurityStore::delete([self::key('short', $email), self::key('daily', $email)]);
    }

    /**
     * Whether an account can be reset with an authenticator code at all.
     * Accounts with any admin permission cannot: they need the link sent by email.
     */
    public static function isEligible(?array $user): bool
    {
        return $user !== null
            && ($user['two_fa_enabled'] ?? 'false') === 'true'
            && (string) ($user['two_fa_key'] ?? '') !== ''
            && ($user['deleted'] ?? 'false') !== 'true'
            && ($user['banned'] ?? 'false') !== 'true'
            && !self::isAdmin(PermissionHelper::getPermissionNodesForRole((int) ($user['role_id'] ?? 0)));
    }

    /** @param list<string> $permissions */
    public static function isAdmin(array $permissions): bool
    {
        return array_any($permissions, static fn (string $node): bool => str_starts_with($node, 'admin.'));
    }

    private static function key(string $window, string $email): string
    {
        // The email column compares case-insensitively, so case variants share one counter.
        return '2fa_reset:' . $window . ':' . hash('sha256', strtolower(trim($email)));
    }
}
