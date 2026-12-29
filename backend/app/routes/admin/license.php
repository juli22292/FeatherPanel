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

use App\App;
use App\Permissions;
use App\Controllers\Admin\LicenseController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouteCollection;

return function (RouteCollection $routes): void {
    $app = App::getInstance(true);
    $app->registerAdminRoute(
        $routes,
        'admin-license-status',
        '/api/admin/license',
        fn (Request $request) => (new LicenseController())->status(),
        Permissions::ADMIN_ROOT,
        ['GET'],
    );
    $app->registerAdminRoute(
        $routes,
        'admin-license-activate',
        '/api/admin/license',
        fn (Request $request) => (new LicenseController())->activate($request),
        Permissions::ADMIN_ROOT,
        ['POST'],
    );
    $app->registerAdminRoute(
        $routes,
        'admin-license-issuer-status',
        '/api/admin/license/issuer',
        fn (Request $request) => (new LicenseController())->issuerStatus(),
        Permissions::ADMIN_ROOT,
        ['GET'],
    );
    $app->registerAdminRoute(
        $routes,
        'admin-license-issuer-key-set',
        '/api/admin/license/issuer',
        fn (Request $request) => (new LicenseController())->setSigningKey($request),
        Permissions::ADMIN_ROOT,
        ['PUT'],
    );
    $app->registerAdminRoute(
        $routes,
        'admin-license-issuer-key-remove',
        '/api/admin/license/issuer',
        fn (Request $request) => (new LicenseController())->removeSigningKey(),
        Permissions::ADMIN_ROOT,
        ['DELETE'],
    );
    $app->registerAdminRoute(
        $routes,
        'admin-license-issuer-github',
        '/api/admin/license/issuer/github',
        fn (Request $request) => (new LicenseController())->setGithubToken($request),
        Permissions::ADMIN_ROOT,
        ['PUT'],
    );
    $app->registerAdminRoute(
        $routes,
        'admin-license-issuer-issue',
        '/api/admin/license/issuer/keys',
        fn (Request $request) => (new LicenseController())->issue($request),
        Permissions::ADMIN_ROOT,
        ['POST'],
    );
    $app->registerAdminRoute(
        $routes,
        'admin-license-issuer-revoke',
        '/api/admin/license/issuer/keys/{kid}/revoke',
        fn (Request $request, array $args) => (new LicenseController())->revoke((string) $args['kid']),
        Permissions::ADMIN_ROOT,
        ['POST'],
    );
    $app->registerAdminRoute(
        $routes,
        'admin-license-issuer-control-create',
        '/api/admin/license/issuer/control',
        fn (Request $request) => (new LicenseController())->createControlToken($request),
        Permissions::ADMIN_ROOT,
        ['POST'],
    );
    $app->registerAdminRoute(
        $routes,
        'admin-license-issuer-control-remove',
        '/api/admin/license/issuer/control',
        fn (Request $request) => (new LicenseController())->removeControlToken($request),
        Permissions::ADMIN_ROOT,
        ['DELETE'],
    );
    $app->registerAdminRoute(
        $routes,
        'admin-license-official-status',
        '/api/admin/license/official',
        fn (Request $request) => (new LicenseController())->officialStatus(),
        Permissions::ADMIN_ROOT,
        ['GET'],
    );
    $app->registerAdminRoute(
        $routes,
        'admin-license-official-start',
        '/api/admin/license/official',
        fn (Request $request) => (new LicenseController())->startOfficial($request),
        Permissions::ADMIN_ROOT,
        ['POST'],
    );
};
