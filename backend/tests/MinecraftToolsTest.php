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

use App\Services\MinecraftTools\MinecraftTools;
use App\Services\MinecraftTools\VanillaTweaksVersion;
use App\Services\MinecraftTools\Providers\PolymartPluginService;
use PHPUnit\Framework\TestCase;

final class MinecraftToolsTest extends TestCase
{
    public function testAutomaticModeOnlyMatchesMinecraftJavaSpells(): void
    {
        $tool = MinecraftTools::defaults()[MinecraftTools::PLUGINS];
        $spell = static fn (string $name, string $startup, string $features = '[]'): array => ['id' => 1, 'name' => $name, 'startup' => $startup, 'features' => $features];

        self::assertTrue(MinecraftTools::allows($spell('Anything', './start.sh', '["eula"]'), $tool));
        self::assertTrue(MinecraftTools::allows($spell('Custom', 'java -jar {{SERVER_JARFILE}}'), $tool));
        self::assertTrue(MinecraftTools::allows($spell('Velocity', 'java -jar proxy.jar'), $tool));
        self::assertFalse(MinecraftTools::allows($spell('Lavalink', 'java -jar Lavalink.jar'), $tool));
        self::assertFalse(MinecraftTools::allows($spell('Minecraft Bedrock', './bedrock_server'), $tool));
        self::assertFalse(MinecraftTools::allows(null, $tool));
    }

    public function testAdministratorsCanLimitOrTurnOffATool(): void
    {
        $spell = ['id' => 7, 'name' => 'Rust', 'startup' => './rust', 'features' => null];
        $tool = MinecraftTools::defaults()[MinecraftTools::DATAPACKS];

        self::assertTrue(MinecraftTools::allows($spell, [...$tool, 'spell_mode' => 'all']));
        self::assertTrue(MinecraftTools::allows($spell, [...$tool, 'spell_mode' => 'selected', 'spell_ids' => [7]]));
        self::assertFalse(MinecraftTools::allows($spell, [...$tool, 'spell_mode' => 'selected', 'spell_ids' => [8]]));
        self::assertFalse(MinecraftTools::allows($spell, [...$tool, 'spell_mode' => 'all', 'enabled' => false]));
    }

    public function testSettingsAreValidated(): void
    {
        $plugins = MinecraftTools::defaults()[MinecraftTools::PLUGINS];
        self::assertSame($plugins, MinecraftTools::normalize(MinecraftTools::PLUGINS, $plugins));
        self::assertSame(['hangar'], MinecraftTools::normalize(MinecraftTools::PLUGINS, [...$plugins, 'providers' => ['evil', 'hangar']])['providers']);
        self::assertNull(MinecraftTools::normalize(MinecraftTools::PLUGINS, [...$plugins, 'spell_ids' => ['1']]));
        self::assertNull(MinecraftTools::normalize(MinecraftTools::PLUGINS, [...$plugins, 'spell_mode' => 'other']));
        self::assertNull(MinecraftTools::normalize(MinecraftTools::PLUGINS, null));
    }

    public function testFileAndWorldNamesCannotLeaveTheirDirectory(): void
    {
        self::assertSame('ViaVersion-5.0.jar', MinecraftTools::jarFileName('ViaVersion-5.0.jar', 'x'));
        self::assertSame('evil.jar', MinecraftTools::jarFileName('../../evil.jar', 'x'));
        self::assertSame('evil.jar', MinecraftTools::jarFileName('..\\..\\evil', 'x'));
        self::assertSame('12345.jar', MinecraftTools::jarFileName(null, '12345'));
        self::assertSame('world_nether', MinecraftTools::worldName('/world_nether/'));
        self::assertNull(MinecraftTools::worldName('..'));
        self::assertNull(MinecraftTools::worldName('world/../../other'));
        self::assertNull(MinecraftTools::worldName(['world']));
    }

    public function testVersionFoldersMapToVanillaTweaksVersions(): void
    {
        self::assertSame('1.21', VanillaTweaksVersion::pickNewest(['1.9.4', '1.21.5', 'custom']));
        self::assertSame('26.1', VanillaTweaksVersion::pickNewest(['1.21.5', '26.1.2']));
        self::assertNull(VanillaTweaksVersion::pickNewest([]));
    }

    public function testDownloadNamesTellJarsFromOtherFiles(): void
    {
        self::assertSame('My Plugin.jar', PolymartPluginService::dispositionName('attachment; filename="My Plugin.jar"'));
        self::assertSame('map.zip', PolymartPluginService::dispositionName('attachment; filename=map.zip; size=3'));
        self::assertSame('ä.jar', PolymartPluginService::dispositionName("attachment; filename=\"a.jar\"; filename*=UTF-8''%C3%A4.jar"));
        self::assertNull(PolymartPluginService::dispositionName('inline'));
    }
}
