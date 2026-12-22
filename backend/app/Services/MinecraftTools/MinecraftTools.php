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

namespace App\Services\MinecraftTools;

use App\App;
use App\Config\ConfigInterface;
use App\Plugins\PluginSettings;
use App\Services\MinecraftTools\Providers\PluginProvider;

/**
 * Settings of the built-in Minecraft tools (plugin manager and datapack installer), and which
 * servers get them.
 */
final class MinecraftTools
{
    public const PLUGINS = 'plugins';
    public const DATAPACKS = 'datapacks';

    /** auto: spells that look like Minecraft Java, all: every server, selected: only spell_ids. */
    public const SPELL_MODES = ['auto', 'all', 'selected'];
    public const MAX_SPELLS = 500;

    /** Addons these tools replace. */
    public const LEGACY_ADDONS = ['minecraftpluginmanger', 'minecraftdatapackinstaller'];

    private const JAVA_NAME = '/minecraft|paper|purpur|spigot|bukkit|folia|velocity|bungee|waterfall|sponge|fabric|forge|quilt/i';

    public static function settings(): array
    {
        $value = App::getInstance(true)->getConfig()->getSetting(ConfigInterface::SERVER_MINECRAFT_TOOLS, '{}');
        $stored = json_decode($value ?? '{}', true);
        $settings = self::defaults();
        foreach (array_keys($settings) as $tool) {
            $normalized = self::normalize($tool, is_array($stored) ? ($stored[$tool] ?? null) : null);
            $settings[$tool] = $normalized ?? $settings[$tool];
        }

        return $settings;
    }

    public static function defaults(): array
    {
        return [
            self::PLUGINS => [
                'enabled' => true,
                'spell_mode' => 'auto',
                'spell_ids' => [],
                'providers' => array_column(PluginProvider::cases(), 'value'),
            ],
            self::DATAPACKS => ['enabled' => true, 'spell_mode' => 'auto', 'spell_ids' => []],
        ];
    }

    /** Cleaned settings of one tool, or null when they are not valid. */
    public static function normalize(string $tool, mixed $input): ?array
    {
        if (!is_array($input) || !is_bool($input['enabled'] ?? null)
            || !in_array($input['spell_mode'] ?? null, self::SPELL_MODES, true)) {
            return null;
        }
        $spellIds = $input['spell_ids'] ?? [];
        if (!is_array($spellIds) || !array_is_list($spellIds) || count($spellIds) > self::MAX_SPELLS) {
            return null;
        }
        foreach ($spellIds as $id) {
            if (!is_int($id) || $id < 1) {
                return null;
            }
        }
        $normalized = [
            'enabled' => $input['enabled'],
            'spell_mode' => $input['spell_mode'],
            'spell_ids' => array_values(array_unique($spellIds)),
        ];
        if ($tool === self::PLUGINS) {
            $providers = $input['providers'] ?? null;
            if (!is_array($providers)) {
                return null;
            }
            // Keep the fixed order of the enum, whatever order the page sent.
            $normalized['providers'] = array_values(array_filter(
                array_column(PluginProvider::cases(), 'value'),
                static fn (string $provider): bool => in_array($provider, $providers, true),
            ));
        }

        return $normalized;
    }

    /** @return array{plugins: bool, datapacks: bool} */
    public static function availability(?array $spell, array $settings): array
    {
        return [
            self::PLUGINS => self::allows($spell, $settings[self::PLUGINS]),
            self::DATAPACKS => self::allows($spell, $settings[self::DATAPACKS]),
        ];
    }

    public static function allows(?array $spell, array $tool): bool
    {
        if (!$tool['enabled']) {
            return false;
        }

        return match ($tool['spell_mode']) {
            'all' => true,
            'selected' => $spell !== null && in_array((int) $spell['id'], $tool['spell_ids'], true),
            default => $spell !== null && self::isMinecraftJava($spell),
        };
    }

    public static function isMinecraftJava(array $spell): bool
    {
        $features = $spell['features'] ?? [];
        if (is_string($features)) {
            $features = json_decode($features, true);
        }
        if (is_array($features) && in_array('eula', $features, true)) {
            return true;
        }
        $startup = (string) ($spell['startup'] ?? '');

        return str_contains($startup, 'SERVER_JARFILE')
            || (preg_match('/\bjava\b/i', $startup) === 1 && preg_match(self::JAVA_NAME, (string) ($spell['name'] ?? '')) === 1);
    }

    /** The key saved here, or the one from the former addon until an administrator changes it. */
    public static function curseForgeKey(): string
    {
        $key = App::getInstance(true)->getConfig()->getSetting(ConfigInterface::SERVER_MINECRAFT_CURSEFORGE_KEY, null);
        if ($key !== null) {
            return trim($key);
        }
        try {
            $key = trim((string) PluginSettings::getSetting('minecraftpluginmanger', 'curseforge_api_key'));
        } catch (\Throwable) {
            return '';
        }
        if ($key !== '') {
            // Uninstalling the addon can remove its settings, so keep an own copy.
            App::getInstance(true)->getConfig()->setSetting(ConfigInterface::SERVER_MINECRAFT_CURSEFORGE_KEY, $key);
        }

        return $key;
    }

    /** Providers users can pick: the enabled ones, CurseForge only with an API key. */
    public static function usableProviders(array $settings): array
    {
        return array_values(array_filter(
            $settings[self::PLUGINS]['providers'],
            static fn (string $provider): bool => $provider !== PluginProvider::CurseForge->value || self::curseForgeKey() !== '',
        ));
    }

    /** File name for /plugins: no path parts, always a .jar. */
    public static function jarFileName(?string $name, string $fallback): string
    {
        $clean = static fn (string $value): string => trim((string) preg_replace('/[^A-Za-z0-9 ._+()\[\]-]+/', '-', basename(str_replace('\\', '/', $value))), ' .-');
        $file = $clean((string) $name);
        if ($file === '' || strtolower($file) === 'jar') {
            $file = $clean($fallback) ?: 'plugin';
        }
        $file = (string) preg_replace('/\.jar$/i', '', $file);

        return substr($file, 0, 180) . '.jar';
    }

    /** Name of a world directory in the server root, or null when it is not a plain directory name. */
    public static function worldName(mixed $name): ?string
    {
        if (!is_string($name)) {
            return null;
        }
        $name = trim($name, '/');
        if ($name === '' || $name === '.' || $name === '..' || strlen($name) > 255 || preg_match('#[/\\\\\x00-\x1f]#', $name) === 1) {
            return null;
        }

        return $name;
    }
}
