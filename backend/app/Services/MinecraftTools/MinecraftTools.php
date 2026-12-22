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
use App\Services\MinecraftTools\Content\ContentSource;
use App\Services\MinecraftTools\Providers\PluginProvider;

/**
 * Settings of the built-in Minecraft tools, and which servers get them.
 */
final class MinecraftTools
{
    public const PLUGINS = 'plugins';
    public const DATAPACKS = 'datapacks';
    public const MODS = 'mods';
    public const MODPACKS = 'modpacks';
    public const VERSIONS = 'versions';
    public const PLAYERS = 'players';
    public const UTILS = 'utils';

    /** auto: spells that look like Minecraft Java, all: every server, selected: only spell_ids. */
    public const SPELL_MODES = ['auto', 'all', 'selected'];
    public const MAX_SPELLS = 500;

    /** Addons these tools replace. */
    public const LEGACY_ADDONS = ['minecraftpluginmanger', 'minecraftdatapackinstaller'];

    private const JAVA_NAME = '/minecraft|paper|purpur|spigot|bukkit|folia|velocity|bungee|waterfall|sponge|fabric|forge|quilt/i';

    /** Server software that loads mods; hybrids load plugins as well. */
    private const MOD_NAME = '/fabric|forge|quilt|sponge|modpack|modrinth|\bftb\b|feed the beast|technic|arclight|mohist|magma|ketting|youer|catserver|cardboard/i';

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
        $tool = ['enabled' => true, 'spell_mode' => 'auto', 'spell_ids' => []];

        return [
            self::PLUGINS => [...$tool, 'providers' => self::sources(self::PLUGINS)],
            self::DATAPACKS => $tool,
            self::MODS => [...$tool, 'providers' => self::sources(self::MODS)],
            self::MODPACKS => [...$tool, 'providers' => self::sources(self::MODPACKS)],
            self::VERSIONS => $tool,
            self::PLAYERS => $tool,
            self::UTILS => $tool,
        ];
    }

    /** Every site a tool can load from; empty for tools without a choice of sources. */
    public static function sources(string $tool): array
    {
        return match ($tool) {
            self::PLUGINS => array_column(PluginProvider::cases(), 'value'),
            self::MODS => ['modrinth', 'curseforge'],
            self::MODPACKS => ['modrinth', 'curseforge', 'ftb'],
            default => [],
        };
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
        $sources = self::sources($tool);
        if ($sources !== []) {
            $providers = $input['providers'] ?? null;
            if (!is_array($providers)) {
                return null;
            }
            // Keep the fixed order, whatever order the page sent.
            $normalized['providers'] = array_values(array_filter(
                $sources,
                static fn (string $provider): bool => in_array($provider, $providers, true),
            ));
        }

        return $normalized;
    }

    /**
     * @param string|null $loader software the tools installed on the server, which counts more than its spell
     *
     * @return array<string, bool> tool => whether the server gets it
     */
    public static function availability(?array $spell, array $settings, ?string $loader = null): array
    {
        $available = array_map(static fn (array $tool): bool => self::allows($spell, $tool), $settings);
        if ($available[self::MODS] && $settings[self::MODS]['spell_mode'] === 'auto') {
            $available[self::MODS] = $loader !== null
                ? in_array($loader, ContentSource::LOADERS, true)
                : self::isModded($spell ?? []);
        }

        return $available;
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

    /** Whether a spell runs a mod loader, judged by its name and startup command. */
    public static function isModded(array $spell): bool
    {
        return self::isMinecraftJava($spell)
            && preg_match(self::MOD_NAME, ($spell['name'] ?? '') . ' ' . ($spell['startup'] ?? '')) === 1;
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
    public static function usableProviders(array $settings, string $tool = self::PLUGINS): array
    {
        return array_values(array_filter(
            $settings[$tool]['providers'],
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

    /** Name of the server jar the spell starts, from its SERVER_JARFILE variable. */
    public static function serverJar(array $variables): string
    {
        foreach ($variables as $variable) {
            if (($variable['env_variable'] ?? '') === 'SERVER_JARFILE') {
                $value = trim((string) ($variable['variable_value'] ?? '')) ?: trim((string) ($variable['default_value'] ?? ''));
                if (preg_match('/^[A-Za-z0-9 ._+-]{1,180}\.jar$/i', $value) === 1 && $value[0] !== '.' && $value[0] !== '-') {
                    return $value;
                }
            }
        }

        return 'server.jar';
    }

    /** Java version a Minecraft version needs. */
    public static function javaFor(string $minecraft): int
    {
        return match (true) {
            preg_match('/^\d+(\.\d+)+/', $minecraft, $match) !== 1 => 21,
            version_compare($match[0], '26.1', '>=') => 25,
            version_compare($match[0], '1.20.5', '>=') => 21,
            version_compare($match[0], '1.17', '>=') => 17,
            default => 8,
        };
    }

    /** Java version of a Docker image name, or null when the name does not tell. */
    public static function imageJava(string $image): ?int
    {
        return preg_match('/(?:java|jdk|jre|openjdk|temurin)[^\/]*?[_:-]?(\d{1,2})(?!\d)/i', $image, $match) === 1 ? (int) $match[1] : null;
    }

    /**
     * Docker image of the spell that runs $java. Modern Minecraft also runs on newer Java
     * versions, versions before 1.17 only on Java 8. Null when the current one fits or none does.
     *
     * @param string[] $images
     */
    public static function betterImage(string $current, array $images, int $java): ?string
    {
        $fits = static fn (?int $found): bool => $found !== null && ($found === $java || ($java >= 17 && $found > $java));
        if ($fits(self::imageJava($current))) {
            return null;
        }
        $best = null;
        foreach ($images as $image) {
            $found = self::imageJava($image);
            if ($fits($found) && ($best === null || $found < self::imageJava($best))) {
                $best = $image;
            }
        }

        return $best;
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

    /** server.properties with other values. Characters outside ASCII are escaped, which every version reads. */
    public static function withProperties(string $content, array $values): string
    {
        $lines = $content === '' ? [] : preg_split('/\R/', rtrim($content));
        foreach ($values as $key => $value) {
            $utf16 = array_values(unpack('n*', mb_convert_encoding((string) $value, 'UTF-16BE', 'UTF-8')) ?: []);
            $line = $key . '=';
            foreach ($utf16 as $unit) {
                $line .= match (true) {
                    $unit === 10 => '\n',
                    $unit === 92 => '\\\\',
                    $unit < 32 => '',
                    $unit > 126 => sprintf('\u%04X', $unit),
                    default => chr($unit),
                };
            }
            $position = null;
            foreach ($lines as $index => $existing) {
                if (preg_match('/^\s*' . preg_quote($key, '/') . '\s*[=:]/', $existing) === 1) {
                    $position = $index;
                    break;
                }
            }
            $position === null ? $lines[] = $line : $lines[$position] = $line;
        }

        return implode("\n", $lines) . "\n";
    }

    /** Text of a value in server.properties, with its escapes resolved. */
    public static function propertyValue(string $value): string
    {
        $value = preg_replace_callback(
            '/(?:\\\\u[0-9A-Fa-f]{4})+/',
            static fn (array $match): string => mb_convert_encoding(pack('H*', str_replace('\u', '', $match[0])), 'UTF-8', 'UTF-16BE'),
            $value,
        ) ?? $value;

        return preg_replace_callback('/\\\\(.)/us', static fn (array $match): string => match ($match[1]) {
            'n' => "\n",
            't' => "\t",
            'r' => '',
            default => $match[1],
        }, $value) ?? $value;
    }
}
