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

use PHPUnit\Framework\TestCase;
use App\Services\Updates\OfficialReset;

/**
 * The reset removes tables, so its result is checked on a real panel by deploy/fork-updater/official_switch_check.py.
 * This test makes sure that new migrations of this fork are not forgotten.
 */
class OfficialResetTest extends TestCase
{
    /** Newest migration of the official release in OfficialReset::UPSTREAM_VERSION. */
    private const LAST_UPSTREAM_MIGRATION = '2026-12-15';

    public function testListedMigrationsExist(): void
    {
        foreach ($this->constant('MIGRATIONS') as $script) {
            $this->assertFileExists(__DIR__ . '/../../storage/migrations/' . $script);
        }
    }

    public function testNewMigrationsOfThisForkAreReset(): void
    {
        $listed = $this->constant('MIGRATIONS');
        foreach (glob(__DIR__ . '/../../storage/migrations/*.sql') ?: [] as $path) {
            $script = basename($path);
            if (substr($script, 0, 10) > self::LAST_UPSTREAM_MIGRATION) {
                $this->assertContains($script, $listed, "Add {$script} and what it changes to OfficialReset");
            }
        }
    }

    public function testEveryLicenseSettingIsReset(): void
    {
        $settings = $this->constant('SETTINGS');
        foreach ((new ReflectionClass(App\Config\ConfigInterface::class))->getConstants() as $name => $value) {
            if (str_starts_with($name, 'PANEL_LICENSE_') || str_starts_with($name, 'SERVER_MINECRAFT_')) {
                $this->assertContains($value, $settings, $name);
            }
        }
    }

    /** @return list<string> */
    private function constant(string $name): array
    {
        return (new ReflectionClassConstant(OfficialReset::class, $name))->getValue();
    }
}
