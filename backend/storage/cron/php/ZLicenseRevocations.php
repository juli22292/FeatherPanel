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


namespace App\Cron;

use App\App;
use App\Services\License\PanelLicense;
use App\Services\License\LicenseReport;

/**
 * Refreshes the list of revoked activation keys from GitHub once per hour, so a
 * revoked key stops working without a panel update. A failed fetch keeps the
 * last list.
 */
class ZLicenseRevocations implements TimeTask
{
    public function run()
    {
        $cron = new Cron('license-revocations', '1H');
        try {
            $cron->runIfDue(function () {
                if (!PanelLicense::refreshRevocations()) {
                    App::getInstance(false, true)->getLogger()->warning('Could not refresh the activation key revocation list');
                }
                if (!LicenseReport::send()) {
                    App::getInstance(false, true)->getLogger()->warning('The report to the panel owner was not answered');
                }
            }, getenv('FP_CRON_FORCE') === '1');
        } catch (\Exception $e) {
            App::getInstance(false, true)->getLogger()->error('Failed to refresh license revocations: ' . $e->getMessage());
        }
    }
}
