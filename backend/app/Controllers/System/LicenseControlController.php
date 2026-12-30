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

namespace App\Controllers\System;

use App\App;
use App\Helpers\ApiResponse;
use App\Config\ConfigInterface;
use App\CloudFlare\CloudFlareRealIP;
use App\Services\License\PanelLicense;
use App\Services\License\LicenseIssuer;
use App\Services\License\LicensePanels;
use App\Services\License\LicenseActivation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Issuer mode: reports of other panels and the interface for the owner's Admin Control Center.
 * The access token of the Control Center opens these license functions and nothing else in the panel.
 */
final class LicenseControlController
{
    public function report(Request $request): Response
    {
        if (!LicenseIssuer::isEnabled()) {
            return self::notFound();
        }
        $answer = LicensePanels::receive(self::body($request), (string) CloudFlareRealIP::getRealIP());
        if ($answer === null) {
            return ApiResponse::error('The report is not valid', 'LICENSE_REPORT_INVALID', 422);
        }

        return ApiResponse::success(['answer' => $answer], 'Report received', 200);
    }

    /** A customer panel exchanges its activation key for the signed license. */
    public function activate(Request $request): Response
    {
        if (!LicenseIssuer::isEnabled()) {
            return self::notFound();
        }
        $result = LicenseActivation::answer(self::body($request));
        if ($result['answer'] === null) {
            return ApiResponse::error('The activation key is not valid', array_search($result['reason'], LicenseActivation::REFUSALS, true) ?: 'LICENSE_KEY_INVALID', 422);
        }

        return ApiResponse::success(['answer' => $result['answer']], 'Activation key confirmed', 200);
    }

    public function state(Request $request): Response
    {
        if (($refusal = self::refuse($request)) !== null) {
            return $refusal;
        }
        $config = App::getInstance(true)->getConfig();
        $keys = LicenseIssuer::keys();

        return ApiResponse::success([
            'version' => APP_VERSION,
            'url' => (string) $config->getSetting(ConfigInterface::APP_URL, ''),
            'installation_id' => PanelLicense::installationId(),
            'report_url' => $config->getSetting(ConfigInterface::PANEL_LICENSE_REPORT_URL, null),
            'github_configured' => LicenseIssuer::status()['github_configured'],
            'ip_days' => LicensePanels::IP_DAYS,
            'issued' => array_map(
                static fn (array $entry): array => $entry + ($keys[$entry['kid']] ?? ['key' => null, 'note' => '']),
                LicenseIssuer::visible(),
            ),
            'panels' => LicensePanels::all(),
        ], 'License state', 200);
    }

    public function issue(Request $request): Response
    {
        if (($refusal = self::refuse($request)) !== null) {
            return $refusal;
        }
        $body = self::body($request);
        $installation = is_string($body['installation_id'] ?? null) ? strtoupper(trim($body['installation_id'])) : '';
        $label = is_string($body['label'] ?? null) ? trim($body['label']) : '';
        if (!PanelLicense::isInstallationId($installation)) {
            return ApiResponse::error('The installation ID is not valid', 'LICENSE_INSTALLATION_ID_INVALID', 400);
        }
        $expires = $body['expires_at'] ?? null;
        if ($expires !== null && (!is_int($expires) || $expires <= time())) {
            return ApiResponse::error('The end date must be in the future', 'LICENSE_EXPIRY_INVALID', 400);
        }
        $result = LicenseIssuer::issueUntil($installation, $label, $expires);
        if ($result === null) {
            return self::notFound();
        }
        if (is_string($body['note'] ?? null) && trim($body['note']) !== '') {
            LicenseIssuer::describe($result['entry']['kid'], $label, trim($body['note']));
        }

        return ApiResponse::success($result, 'Activation key issued', 201);
    }

    public function describe(Request $request, string $kid): Response
    {
        if (($refusal = self::refuse($request)) !== null) {
            return $refusal;
        }
        $body = self::body($request);
        $label = is_string($body['label'] ?? null) ? trim($body['label']) : '';
        $note = is_string($body['note'] ?? null) ? trim($body['note']) : '';
        if ($label === '') {
            return ApiResponse::error('A name is required', 'LICENSE_LABEL_REQUIRED', 400);
        }

        return LicenseIssuer::describe($kid, $label, $note)
            ? ApiResponse::success(null, 'Saved', 200)
            : ApiResponse::error('This key was not issued here', 'LICENSE_KEY_NOT_FOUND', 404);
    }

    public function revoke(Request $request, string $kid): Response
    {
        if (($refusal = self::refuse($request)) !== null) {
            return $refusal;
        }
        $result = LicenseIssuer::revoke($kid);

        return $result['found']
            ? ApiResponse::success($result, 'Activation key revoked', 200)
            : ApiResponse::error('This key was not issued here', 'LICENSE_KEY_NOT_FOUND', 404);
    }

    public function delete(Request $request, string $kid): Response
    {
        if (($refusal = self::refuse($request)) !== null) {
            return $refusal;
        }

        return match (LicenseIssuer::delete($kid)) {
            true => ApiResponse::success(null, 'Activation key deleted', 200),
            false => ApiResponse::error('Revoke the key first', 'LICENSE_KEY_NOT_REVOKED', 409),
            null => ApiResponse::error('This key was not issued here', 'LICENSE_KEY_NOT_FOUND', 404),
        };
    }

    public function sendNotice(Request $request, string $installation): Response
    {
        if (($refusal = self::refuse($request)) !== null) {
            return $refusal;
        }
        $body = self::body($request);
        $reason = is_string($body['reason'] ?? null) ? trim($body['reason']) : '';
        if ($reason === '') {
            return ApiResponse::error('A reason is required', 'LICENSE_NOTICE_REASON_REQUIRED', 400);
        }

        return LicensePanels::sendNotice($installation, $reason)
            ? ApiResponse::success(null, 'Notice saved', 200)
            : ApiResponse::error('This panel does not report here', 'LICENSE_PANEL_NOT_FOUND', 404);
    }

    public function withdrawNotice(Request $request, string $installation): Response
    {
        if (($refusal = self::refuse($request)) !== null) {
            return $refusal;
        }

        return LicensePanels::withdrawNotice($installation)
            ? ApiResponse::success(null, 'Notice withdrawn', 200)
            : ApiResponse::error('There is no notice for this panel', 'LICENSE_NOTICE_NOT_FOUND', 404);
    }

    private static function refuse(Request $request): ?Response
    {
        if (!LicenseIssuer::isEnabled()) {
            return self::notFound();
        }
        $header = (string) $request->headers->get('Authorization', '');
        if (preg_match('/^Bearer (fpc_[0-9a-f]{64})$/D', $header, $match) !== 1 || !LicenseIssuer::isControlToken($match[1])) {
            return ApiResponse::error('The access token is not valid', 'LICENSE_CONTROL_TOKEN_INVALID', 401);
        }

        return null;
    }

    private static function notFound(): Response
    {
        return ApiResponse::error('This panel does not issue activation keys', 'LICENSE_ISSUER_DISABLED', 404);
    }

    /** @return array<string, mixed> */
    private static function body(Request $request): array
    {
        $body = strlen($request->getContent()) > 16384 ? null : json_decode($request->getContent(), true);

        return is_array($body) ? $body : [];
    }
}
