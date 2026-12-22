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
use App\Services\MinecraftTools\PluginIdentifier;
use App\Services\MinecraftTools\VanillaTweaksVersion;
use App\Controllers\User\Server\MinecraftPluginController;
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

    public function testPluginNameAndVersionComeFromTheJar(): void
    {
        self::assertSame(['name' => 'My Core', 'version' => '1.2'], PluginIdentifier::describe(self::jar('plugin.yml', "main: a.B\nname: 'My Core' # private\r\nversion: 1.2\r\ncommands:\n  name: no\n")));
        self::assertSame(['name' => 'Proxy', 'version' => '3'], PluginIdentifier::describe(self::jar('velocity-plugin.json', '{"id":"proxy","name":"Proxy","version":"3"}')));
        self::assertSame(['name' => null, 'version' => null], PluginIdentifier::describe('not a jar'));
    }

    public function testUpdatesFitTheInstalledBuild(): void
    {
        $version = static fn (string $id, string $loader, string $minecraft, bool $stable = true): array => ['id' => $id, 'name' => $id, 'loaders' => [$loader], 'game_versions' => [$minecraft], 'stable' => $stable];
        $versions = [
            $version('velocity-3', 'velocity', '1.21'),
            $version('paper-3-beta', 'paper', '1.21', false),
            $version('paper-3-new', 'paper', '26.1'),
            $version('paper-2', 'paper', '1.21'),
            $version('paper-1', 'paper', '1.21'),
        ];

        self::assertSame('paper-2', MinecraftPluginController::pickUpdate($versions, 'modrinth', 'paper-1')['version_id'] ?? null);
        self::assertNull(MinecraftPluginController::pickUpdate($versions, 'modrinth', 'paper-2'));
        self::assertNull(MinecraftPluginController::pickUpdate($versions, 'modrinth', 'removed'));
        self::assertSame('PAPER-2', MinecraftPluginController::pickUpdate([['id' => 'VELOCITY-3', 'name' => '3'], ['id' => 'PAPER-2', 'name' => '2']], 'hangar', 'PAPER-1')['version_id'] ?? null);
    }

    private static function jar(string $file, string $content): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'jar');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString($file, $content);
        $zip->close();
        $jar = (string) file_get_contents($path);
        unlink($path);

        return $jar;
    }
}
