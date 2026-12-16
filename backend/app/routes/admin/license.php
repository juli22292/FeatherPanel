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
};
