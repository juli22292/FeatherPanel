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

namespace App\Controllers\Admin;

use App\Chat\Activity;
use App\Chat\Database;
use App\Helpers\DemoGuard;
use App\Helpers\StepUpAuth;
use App\Helpers\ApiResponse;
use App\CloudFlare\CloudFlareRealIP;
use App\Services\Updates\ForkUpdater;
use App\Services\License\PanelLicense;
use App\Services\License\LicenseIssuer;
use App\Services\License\LicenseReport;
use App\Services\License\LicenseActivation;
use App\Services\Updates\OfficialReset;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class LicenseController
{
    public function status(): Response
    {
        return ApiResponse::success(PanelLicense::status() + ['notice' => LicenseReport::notice()], 'License status', 200);
    }

    public function activate(Request $request): Response
    {
        $payload = json_decode($request->getContent() ?? '', true);
        $key = is_array($payload) && is_string($payload['key'] ?? null) ? trim($payload['key']) : '';
        if ($key === '') {
            return ApiResponse::error('An activation key is required', 'LICENSE_KEY_REQUIRED', 400);
        }

        $result = LicenseActivation::activate($key);
        if ($result['reason'] === 'unreachable') {
            return ApiResponse::error('The panel of the provider did not confirm the key', 'LICENSE_ACTIVATION_UNREACHABLE', 503);
        }
        if (!$result['valid']) {
            return ApiResponse::error('The activation key is not valid', array_search($result['reason'], LicenseActivation::REFUSALS, true) ?: 'LICENSE_KEY_INVALID', 422);
        }

        return ApiResponse::success(PanelLicense::status() + ['notice' => LicenseReport::notice()], 'Panel activated', 200);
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

    /** Create the access token for the owner's Admin Control Center. It is shown once. */
    public function createControlToken(Request $request): Response
    {
        if (!LicenseIssuer::isEnabled()) {
            return ApiResponse::error('Issuing is not enabled on this panel', 'LICENSE_ISSUER_DISABLED', 409);
        }
        $refusal = DemoGuard::denyIfDemo() ?? StepUpAuth::require($request, StepUpAuth::ACTION_LICENSE_CONTROL);
        if ($refusal !== null) {
            return $refusal;
        }
        $token = LicenseIssuer::createControlToken();
        self::log($request, 'license_control_token_created', 'Created the access token of the Admin Control Center');

        return ApiResponse::success(['token' => $token] + LicenseIssuer::status(), 'Access token created', 201);
    }

    public function removeControlToken(Request $request): Response
    {
        LicenseIssuer::removeControlToken();
        self::log($request, 'license_control_token_removed', 'Removed the access token of the Admin Control Center');

        return ApiResponse::success(LicenseIssuer::status(), 'Access token removed', 200);
    }

    /** Whether this panel can move to the official FeatherPanel, and what would be lost. */
    public function officialStatus(): Response
    {
        $features = ForkUpdater::health()['features'] ?? null;
        [$status, $history] = is_array($features) ? ForkUpdater::call('/history') : [503, []];
        $latest = $history['data']['entries'][0] ?? null;

        return ApiResponse::success([
            'notice' => LicenseReport::notice(),
            'upstream' => OfficialReset::UPSTREAM_VERSION,
            'blocked' => match (true) {
                LicenseIssuer::isEnabled() => 'issuer',
                !is_array($features) || $status !== 200 => 'updater_missing',
                !in_array('official', $features, true) => 'updater_outdated',
                default => null,
            },
            'busy' => (bool) ($history['data']['busy'] ?? false),
            'last' => is_array($latest) && ($latest['action'] ?? null) === 'official'
                ? ['result' => $latest['result'], 'error' => $latest['error'] ?? null, 'step' => $latest['step'] ?? null, 'finished_at' => $latest['finished_at']]
                : null,
            'lost' => (new OfficialReset(Database::getPdoConnection(), APP_ADDONS_DIR))->summary(),
        ], 'Official FeatherPanel', 200);
    }

    public function startOfficial(Request $request): Response
    {
        $refusal = DemoGuard::denyIfDemo() ?? StepUpAuth::require($request, StepUpAuth::ACTION_PANEL_OFFICIAL);
        if ($refusal !== null) {
            return $refusal;
        }
        if (self::stringField($request, 'confirm') !== 'FeatherPanel') {
            return ApiResponse::error('Type FeatherPanel to confirm', 'OFFICIAL_CONFIRMATION_REQUIRED', 400);
        }
        if (LicenseIssuer::isEnabled()) {
            return ApiResponse::error('This panel issues the activation keys of other panels', 'OFFICIAL_ISSUER_PANEL', 409);
        }
        [$status] = ForkUpdater::call('/official', ['confirm' => 'official']);
        if ($status !== 202) {
            return match ($status) {
                409 => ApiResponse::error('The updater is busy', 'OFFICIAL_UPDATER_BUSY', 409),
                404 => ApiResponse::error('The updater on this server is too old', 'OFFICIAL_UPDATER_OUTDATED', 409),
                default => ApiResponse::error('The updater on this server is not available', 'OFFICIAL_UPDATER_UNAVAILABLE', 503),
            };
        }
        self::log($request, 'trigger_official_switch', 'Started the move to the official FeatherPanel');

        return ApiResponse::success(null, 'Move started', 202);
    }

    private static function log(Request $request, string $name, string $context): void
    {
        Activity::createActivity([
            'user_uuid' => $request->attributes->get('user')['uuid'] ?? null,
            'name' => $name,
            'context' => $context,
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);
    }

    private static function stringField(Request $request, string $name): string
    {
        $payload = json_decode($request->getContent() ?? '', true);

        return is_array($payload) && is_string($payload[$name] ?? null) ? trim($payload[$name]) : '';
    }
}
