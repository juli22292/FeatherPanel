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

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Helpers\ApiResponse;
use App\Services\License\PanelLicense;
use App\Services\License\LicenseIssuer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class LicenseController
{
    public function status(): Response
    {
        return ApiResponse::success(PanelLicense::status(), 'License status', 200);
    }

    public function activate(Request $request): Response
    {
        $payload = json_decode($request->getContent() ?? '', true);
        $key = is_array($payload) && is_string($payload['key'] ?? null) ? trim($payload['key']) : '';
        if ($key === '') {
            return ApiResponse::error('An activation key is required', 'LICENSE_KEY_REQUIRED', 400);
        }

        $result = PanelLicense::activate($key);
        if (!$result['valid']) {
            $codes = [
                'other_installation' => 'LICENSE_KEY_OTHER_INSTALLATION',
                'expired' => 'LICENSE_KEY_EXPIRED',
                'revoked' => 'LICENSE_KEY_REVOKED',
            ];

            return ApiResponse::error('The activation key is not valid', $codes[$result['reason']] ?? 'LICENSE_KEY_INVALID', 422);
        }

        return ApiResponse::success(PanelLicense::status(), 'Panel activated', 200);
    }

    public function issuerStatus(): Response
    {
        return ApiResponse::success(LicenseIssuer::status(), 'License issuer status', 200);
    }

    public function setSigningKey(Request $request): Response
    {
        $key = self::stringField($request, 'signing_key');
        if ($key === '') {
            return ApiResponse::error('The private license key is required', 'LICENSE_SIGNING_KEY_REQUIRED', 400);
        }
        if (!LicenseIssuer::setSigningKey($key)) {
            return ApiResponse::error('This is not the private key that belongs to this release', 'LICENSE_SIGNING_KEY_MISMATCH', 422);
        }

        return ApiResponse::success(LicenseIssuer::status(), 'Issuing enabled', 200);
    }

    public function removeSigningKey(): Response
    {
        LicenseIssuer::removeSigningKey();

        return ApiResponse::success(LicenseIssuer::status(), 'Issuing disabled', 200);
    }

    public function setGithubToken(Request $request): Response
    {
        if (!LicenseIssuer::setGithubToken(self::stringField($request, 'token'))) {
            return ApiResponse::error('The GitHub token is not valid', 'LICENSE_GITHUB_TOKEN_INVALID', 422);
        }

        return ApiResponse::success(LicenseIssuer::status(), 'GitHub token saved', 200);
    }

    public function issue(Request $request): Response
    {
        if (!LicenseIssuer::isEnabled()) {
            return ApiResponse::error('Issuing is not enabled on this panel', 'LICENSE_ISSUER_DISABLED', 409);
        }
        $payload = json_decode($request->getContent() ?? '', true);
        $payload = is_array($payload) ? $payload : [];
        $installation = strtoupper(trim(is_string($payload['installation_id'] ?? null) ? $payload['installation_id'] : ''));
        if (!PanelLicense::isInstallationId($installation)) {
            return ApiResponse::error('The installation ID is not valid', 'LICENSE_INSTALLATION_ID_INVALID', 400);
        }
        $days = $payload['days'] ?? null;
        if ($days !== null && (!is_int($days) || $days < 1 || $days > 36500)) {
            return ApiResponse::error('The validity must be between 1 and 36500 days', 'LICENSE_DAYS_INVALID', 400);
        }
        $label = is_string($payload['label'] ?? null) ? $payload['label'] : null;

        $result = LicenseIssuer::issue($installation, $label, $days);
        if ($result === null) {
            return ApiResponse::error('Issuing is not enabled on this panel', 'LICENSE_ISSUER_DISABLED', 409);
        }

        return ApiResponse::success($result, 'Activation key issued', 201);
    }

    public function revoke(string $kid): Response
    {
        $result = LicenseIssuer::revoke($kid);
        if (!$result['found']) {
            return ApiResponse::error('This key was not issued here', 'LICENSE_KEY_NOT_FOUND', 404);
        }

        return ApiResponse::success($result + LicenseIssuer::status(), 'Activation key revoked', 200);
    }

    private static function stringField(Request $request, string $name): string
    {
        $payload = json_decode($request->getContent() ?? '', true);

        return is_array($payload) && is_string($payload[$name] ?? null) ? trim($payload[$name]) : '';
    }
}
