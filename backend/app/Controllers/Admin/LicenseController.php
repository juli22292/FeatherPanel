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
}
