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

use App\Services\License\PanelLicense;
use Symfony\Component\HttpFoundation\Response;

/**
 * Server-side enforcement of the fork activation gate.
 *
 * While the panel is not activated, every API route returns HTTP 403 except a
 * small allowlist: the public settings/translations the gate itself needs, the
 * authentication flow, the current session lookup, the activation endpoint, and
 * daemon callbacks (so running infrastructure keeps reporting). The allowlist is
 * what lets an administrator always log in and enter a valid key without being
 * locked out, so the gate can never brick a panel it is installed on.
 */
class LicenseGate
{
    /**
     * API path prefixes that stay reachable while the panel is not activated.
     *
     * @var list<string>
     */
    private const ALLOW_PREFIXES = [
        // Public settings (carries license_valid), translations, health, branding, captcha.
        '/api/system',
        // Login, logout, 2FA, passkeys, OIDC, SSO — the admin must be able to sign in.
        '/api/user/auth',
        // Current session + permissions, so the frontend knows whether the viewer is an admin.
        '/api/user/session',
        // Activation status and the activation endpoint itself.
        '/api/admin/license',
        // Daemon / node callbacks (Wings, FeatherQuilld, Proxmox tasks) keep running infra alive.
        '/api/remote',
    ];

    public static function isAllowed(string $path): bool
    {
        foreach (self::ALLOW_PREFIXES as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the refusal for a request made while the panel is not activated,
     * or null when the request may proceed.
     */
    public static function check(string $path): ?Response
    {
        // Only API traffic flows through this router; anything else is served elsewhere.
        if (!str_starts_with($path, '/api/')) {
            return null;
        }

        if (self::isAllowed($path) || PanelLicense::isValid()) {
            return null;
        }

        return ApiResponse::error(
            'This panel has not been activated',
            'LICENSE_REQUIRED',
            403,
        );
    }
}
