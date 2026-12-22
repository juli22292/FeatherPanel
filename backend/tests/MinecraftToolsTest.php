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

use App\Services\MinecraftTools\NbtReader;
use App\Services\MinecraftTools\PlayerData;
use App\Services\MinecraftTools\InstallScript;
use App\Services\MinecraftTools\MinecraftTools;
use App\Services\MinecraftTools\VersionCatalog;
use App\Services\MinecraftTools\VotifierClient;
use App\Services\MinecraftTools\PlaceholderList;
use App\Services\MinecraftTools\PluginIdentifier;
use App\Services\MinecraftTools\VanillaTweaksVersion;
use App\Controllers\User\Server\MinecraftPluginController;
use App\Controllers\User\Server\MinecraftPlayerController;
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

    public function testModManagerOnlyAppearsOnServersThatLoadMods(): void
    {
        $settings = MinecraftTools::defaults();
        $mods = static fn (string $name, ?string $loader = null, array $tool = []): bool => MinecraftTools::availability(
            ['id' => 1, 'name' => $name, 'startup' => 'java -jar {{SERVER_JARFILE}}', 'features' => '["eula"]'],
            [...$settings, MinecraftTools::MODS => [...$settings[MinecraftTools::MODS], ...$tool]],
            $loader,
        )[MinecraftTools::MODS];

        foreach (['Fabric', 'Forge Minecraft', 'NeoForge', 'Quilt', 'CurseForge Generic', 'Mohist'] as $name) {
            self::assertTrue($mods($name), $name);
        }
        foreach (['Paper', 'Purpur', 'Spigot', 'Vanilla Minecraft', 'Velocity'] as $name) {
            self::assertFalse($mods($name), $name);
        }
        // What the version or modpack manager installed counts more than the spell.
        self::assertTrue($mods('Paper', 'fabric'));
        self::assertFalse($mods('Forge Minecraft', 'paper'));
        // A choice of the administrator is kept.
        self::assertTrue($mods('Paper', null, ['spell_mode' => 'all']));
        self::assertTrue($mods('Paper', 'paper', ['spell_mode' => 'selected', 'spell_ids' => [1]]));
        self::assertFalse($mods('Fabric', 'fabric', ['enabled' => false]));
        self::assertTrue(MinecraftTools::availability(['id' => 1, 'name' => 'Paper', 'startup' => 'java -jar paper.jar'], $settings)[MinecraftTools::PLUGINS]);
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

    public function testInstallScriptOnlyTakesSafeFiles(): void
    {
        self::assertSame('mods/a.jar', InstallScript::safePath('./mods//a.jar'));
        foreach (['../a', 'a/../b', '/etc/passwd', '-rf', "a\nb", 'a|b', '', null] as $path) {
            self::assertNull(InstallScript::safePath($path));
        }
        self::assertNull(InstallScript::safeUrl('http://example.com/a.jar'));
        self::assertNull(InstallScript::safeUrl("https://example.com/'; rm -rf /"));

        $script = InstallScript::build([
            'id' => 5,
            'jar' => "ser'ver.jar",
            'loader' => ['type' => 'jar', 'minecraft' => '1.21.4', 'version' => '1.21.4', 'url' => 'https://example.com/a.jar'],
        ]);
        self::assertStringContainsString("JAR='ser'\\''ver.jar'", $script);
        self::assertStringContainsString('/mnt/server/.fp-install-5', $script);

        $this->expectException(\RuntimeException::class);
        InstallScript::build([
            'id' => 5,
            'jar' => 'server.jar',
            'downloads' => [['url' => 'https://example.com/a.jar', 'path' => '../../a.jar']],
            'loader' => ['type' => 'jar', 'minecraft' => '1.21.4', 'version' => '1.21.4', 'url' => 'https://example.com/a.jar'],
        ]);
    }

    public function testJavaFollowsTheMinecraftVersion(): void
    {
        self::assertSame([8, 17, 17, 21, 21, 25], array_map(MinecraftTools::javaFor(...), ['1.12.2', '1.17', '1.20.4', '1.20.5', '1.21.11', '26.1']));
        self::assertSame('1.21.4', VersionCatalog::neoForgeMinecraft('21.4.10-beta'));
    }

    public function testServerPropertiesKeepEverythingElse(): void
    {
        $text = "§aHello\nä😀\\";
        $saved = MinecraftTools::withProperties("#c\nmotd=old\nmax-players=5\n", ['motd' => $text, 'level-seed' => '7']);
        self::assertSame("#c\nmotd=\\u00A7aHello\\n\\u00E4\\uD83D\\uDE00\\\\\nmax-players=5\nlevel-seed=7\n", $saved);
        self::assertSame($text, MinecraftTools::propertyValue(substr(explode("\n", $saved)[1], 5)));
    }

    public function testPlayerDataOfOldAndNewVersions(): void
    {
        $string = static fn (string $text): string => pack('n', strlen($text)) . $text;
        $old = "\x01" . $string('Slot') . "\x67" . "\x08" . $string('id') . $string('minecraft:diamond_helmet') . "\x01" . $string('Count') . "\x01\x00";
        $new = "\x08" . $string('id') . $string('minecraft:iron_boots') . "\x03" . $string('count') . pack('N', 1)
            . "\x0a" . $string('components') . "\x08" . $string('minecraft:custom_name') . $string('{"text":"A","extra":["b"]}') . "\x00\x00";
        $data = NbtReader::read((string) gzencode(
            "\x0a" . $string('') . "\x05" . $string('Health') . pack('G', 17.5) . "\x03" . $string('XpLevel') . pack('N', 12)
            . "\x09" . $string('Inventory') . "\x0a" . pack('N', 1) . $old
            . "\x0a" . $string('equipment') . "\x0a" . $string('feet') . $new . "\x00\x00"
        ));
        $player = PlayerData::summary($data);

        self::assertSame(17.5, $player['health']);
        self::assertSame(12, $player['level']);
        self::assertSame('minecraft:diamond_helmet', $player['equipment']['head']['id']);
        self::assertSame('Ab', $player['equipment']['feet']['name']);
        self::assertSame('b50ad385-829d-3141-a216-7e7d7539ba7f', PlayerData::offlineUuid('Notch'));

        $this->expectException(\RuntimeException::class);
        NbtReader::read("\x0a\x00\x00\x0a\x00");
    }

    public function testPlayerCommandsOnlyTakeWhatTheyNeed(): void
    {
        self::assertSame('ban Steve Too loud', MinecraftPlayerController::command('ban', 'Steve', '', 'Too loud'));
        self::assertSame('kick Steve', MinecraftPlayerController::command('kick', 'Steve', '', ''));
        self::assertSame('whitelist off', MinecraftPlayerController::command('whitelist-off', '', '', ''));
        self::assertSame('tp Steve -10 64.5 200', MinecraftPlayerController::command('teleport', 'Steve', '', '-10 64.5 200'));
        self::assertSame('tp Steve Alex', MinecraftPlayerController::command('teleport', 'Steve', '', 'Alex'));
        self::assertNull(MinecraftPlayerController::command('teleport', 'Steve', '', '@e[type=cow]'));
        self::assertNull(MinecraftPlayerController::command('gamemode', 'Steve', '', 'god'));
    }

    public function testVotesAreReadableByVotifier(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $public = openssl_pkey_get_details($key)['key'];
        openssl_private_decrypt(VotifierClient::v1Message('Steve', 'Test', $public, 5), $vote, $key);
        self::assertSame("VOTE\nTest\nSteve\n127.0.0.1\n5\n", $vote);

        $message = VotifierClient::v2Message('Steve', 'Test', 'token', 'abc', 5);
        self::assertSame(['magic' => 0x733A, 'length' => strlen($message) - 4], unpack('nmagic/nlength', $message));
        $json = json_decode(substr($message, 4), true);
        self::assertSame(base64_encode(hash_hmac('sha256', $json['payload'], 'token', true)), $json['signature']);
        self::assertSame('abc', json_decode($json['payload'], true)['challenge']);
    }

    public function testPlaceholdersComeFromTheWikiPage(): void
    {
        $list = PlaceholderList::parse("- ### **A**\n    - **[Armor](#armor)**\n- ### **[Armor](https://example.com)**\n  > /papi ecloud download Armor\n  ```\n  %armor_has_SLOT% - worn?\n  no placeholder\n  ```\n");
        self::assertSame([[
            'name' => 'Armor',
            'url' => 'https://example.com',
            'download' => 'Armor',
            'placeholders' => [['placeholder' => '%armor_has_SLOT%', 'description' => 'worn?']],
        ]], $list);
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
