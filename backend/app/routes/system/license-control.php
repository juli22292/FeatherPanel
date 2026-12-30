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

use App\App;
use RateLimit\Rate;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouteCollection;
use App\Controllers\System\LicenseControlController;

return function (RouteCollection $routes): void {
    $app = App::getInstance(true);
    $app->registerApiRoute(
        $routes,
        'license-report',
        '/api/system/license-report',
        static fn (Request $request) => (new LicenseControlController())->report($request),
        ['POST'],
        Rate::perMinute(20),
        'license-report',
    );
    $app->registerApiRoute(
        $routes,
        'license-activate',
        '/api/system/license-activate',
        static fn (Request $request) => (new LicenseControlController())->activate($request),
        ['POST'],
        Rate::perMinute(20),
        'license-activate',
    );
    $control = [
        ['state', 'GET', '', static fn (Request $request) => (new LicenseControlController())->state($request)],
        ['issue', 'POST', '/keys', static fn (Request $request) => (new LicenseControlController())->issue($request)],
        ['describe', 'PATCH', '/keys/{kid}', static fn (Request $request, array $args) => (new LicenseControlController())->describe($request, (string) $args['kid'])],
        ['revoke', 'POST', '/keys/{kid}/revoke', static fn (Request $request, array $args) => (new LicenseControlController())->revoke($request, (string) $args['kid'])],
        ['delete', 'DELETE', '/keys/{kid}', static fn (Request $request, array $args) => (new LicenseControlController())->delete($request, (string) $args['kid'])],
        ['notice-send', 'PUT', '/panels/{installation}/notice', static fn (Request $request, array $args) => (new LicenseControlController())->sendNotice($request, (string) $args['installation'])],
        ['notice-withdraw', 'DELETE', '/panels/{installation}/notice', static fn (Request $request, array $args) => (new LicenseControlController())->withdrawNotice($request, (string) $args['installation'])],
    ];
    foreach ($control as [$name, $method, $path, $controller]) {
        $app->registerApiRoute(
            $routes,
            'license-control-' . $name,
            '/api/system/license-control' . $path,
            $controller,
            [$method],
            Rate::perMinute(120),
            'license-control',
        );
    }
};
