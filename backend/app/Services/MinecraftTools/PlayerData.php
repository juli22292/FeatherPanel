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

namespace App\Services\MinecraftTools;

/** Turns the player files of Minecraft (NBT, stats, advancements) of every version into one simple shape. */
final class PlayerData
{
    private const GAMEMODES = ['survival', 'creative', 'adventure', 'spectator'];
    /** Old numbered armor slots of the inventory list. */
    private const ARMOR = [100 => 'feet', 101 => 'legs', 102 => 'chest', 103 => 'head', -106 => 'offhand'];
    private const MAX_ITEMS = 200;

    /** @param array $nbt root of <uuid>.dat */
    public static function summary(array $nbt): array
    {
        $inventory = [];
        $equipment = [];
        foreach (self::list($nbt['Inventory'] ?? null) as $entry) {
            $item = self::item($entry);
            if ($item === null) {
                continue;
            }
            $slot = (int) ($entry['Slot'] ?? 0);
            if (isset(self::ARMOR[$slot])) {
                $equipment[self::ARMOR[$slot]] = $item;
            } else {
                $inventory[] = ['slot' => $slot] + $item;
            }
        }
        // Since 1.21.5 armor is stored on its own.
        foreach (is_array($nbt['equipment'] ?? null) ? $nbt['equipment'] : [] as $slot => $entry) {
            $item = in_array($slot, self::ARMOR, true) ? self::item($entry) : null;
            if ($item !== null) {
                $equipment[$slot] = $item;
            }
        }
        $ender = [];
        foreach (self::list($nbt['EnderItems'] ?? null) as $entry) {
            $item = self::item($entry);
            if ($item !== null) {
                $ender[] = ['slot' => (int) ($entry['Slot'] ?? 0)] + $item;
            }
        }
        $position = array_map(static fn (mixed $value): float => round((float) $value, 1), array_slice(self::list($nbt['Pos'] ?? null, false), 0, 3));
        $bukkit = is_array($nbt['bukkit'] ?? null) ? $nbt['bukkit'] : [];

        return [
            'name' => is_string($bukkit['lastKnownName'] ?? null) ? $bukkit['lastKnownName'] : null,
            'health' => round((float) ($nbt['Health'] ?? 0), 1),
            'food' => (int) ($nbt['foodLevel'] ?? 0),
            'level' => (int) ($nbt['XpLevel'] ?? 0),
            'level_progress' => round(max(0.0, min(1.0, (float) ($nbt['XpP'] ?? 0))), 3),
            'gamemode' => self::GAMEMODES[(int) ($nbt['playerGameType'] ?? 0)] ?? 'survival',
            'position' => count($position) === 3 ? $position : null,
            'dimension' => self::dimension($nbt['Dimension'] ?? null),
            'first_played' => self::seconds($bukkit['firstPlayed'] ?? null),
            'last_played' => self::seconds($bukkit['lastPlayed'] ?? null),
            'selected_slot' => (int) ($nbt['SelectedItemSlot'] ?? 0),
            'inventory' => $inventory,
            'equipment' => $equipment,
            'ender_chest' => $ender,
        ];
    }

    /** @return array<string, int> the general statistics by their short name, plus mined/crafted/used sums */
    public static function statistics(array $json): array
    {
        $stats = is_array($json['stats'] ?? null) ? $json['stats'] : [];
        $custom = is_array($stats['minecraft:custom'] ?? null) ? $stats['minecraft:custom'] : [];
        $value = static function (string ...$keys) use ($custom): int {
            foreach ($keys as $key) {
                if (isset($custom['minecraft:' . $key])) {
                    return (int) $custom['minecraft:' . $key];
                }
            }

            return 0;
        };
        $distance = 0;
        foreach ($custom as $key => $amount) {
            if (str_ends_with((string) $key, '_one_cm')) {
                $distance += (int) $amount;
            }
        }
        $sum = static fn (string $group): int => (int) array_sum(array_filter(is_array($stats[$group] ?? null) ? $stats[$group] : [], 'is_numeric'));

        return [
            // Counted in ticks; the old name says minutes, but was ticks as well.
            'playtime_seconds' => intdiv($value('play_time', 'play_one_minute'), 20),
            'deaths' => $value('deaths'),
            'mob_kills' => $value('mob_kills'),
            'player_kills' => $value('player_kills'),
            'jumps' => $value('jump'),
            'distance_meters' => intdiv($distance, 100),
            'blocks_mined' => $sum('minecraft:mined'),
            'items_crafted' => $sum('minecraft:crafted'),
        ];
    }

    /** @return list<array{id: string, done: bool, date: ?string}> without the recipe unlocks */
    public static function advancements(array $json): array
    {
        $list = [];
        foreach ($json as $id => $entry) {
            if (!is_array($entry) || !str_contains((string) $id, ':') || str_contains((string) $id, ':recipes/')) {
                continue;
            }
            $dates = array_filter(is_array($entry['criteria'] ?? null) ? $entry['criteria'] : [], 'is_string');
            $list[] = [
                'id' => (string) $id,
                'done' => ($entry['done'] ?? false) === true,
                'date' => $dates === [] ? null : max($dates),
            ];
        }
        usort($list, static fn (array $a, array $b): int => [$b['done'], $b['date'] ?? ''] <=> [$a['done'], $a['date'] ?? '']);

        return $list;
    }

    /** UUID a server in offline mode gives a name. */
    public static function offlineUuid(string $name): string
    {
        $hash = md5('OfflinePlayer:' . $name, true);
        $hash[6] = chr(ord($hash[6]) & 0x0F | 0x30);
        $hash[8] = chr(ord($hash[8]) & 0x3F | 0x80);

        return self::dashed(bin2hex($hash));
    }

    public static function dashed(string $hex): string
    {
        return preg_replace('/^(.{8})(.{4})(.{4})(.{4})(.{12})$/', '$1-$2-$3-$4-$5', $hex) ?? $hex;
    }

    private static function item(mixed $entry): ?array
    {
        if (!is_array($entry) || !is_string($entry['id'] ?? null) || $entry['id'] === 'minecraft:air') {
            return null;
        }
        $components = is_array($entry['components'] ?? null) ? $entry['components'] : [];
        $tag = is_array($entry['tag'] ?? null) ? $entry['tag'] : [];
        $name = $components['minecraft:custom_name'] ?? $tag['display']['Name'] ?? null;

        return [
            'id' => $entry['id'],
            'count' => (int) ($entry['count'] ?? $entry['Count'] ?? 1),
            'name' => $name === null ? null : (mb_substr(self::plain($name), 0, 200) ?: null),
            'damage' => (int) ($components['minecraft:damage'] ?? $tag['Damage'] ?? 0),
            'enchantments' => self::enchantments($components, $tag),
        ];
    }

    /** @return array<string, int> */
    private static function enchantments(array $components, array $tag): array
    {
        $found = [];
        foreach (['minecraft:enchantments', 'minecraft:stored_enchantments'] as $key) {
            $levels = $components[$key] ?? [];
            // 1.20.5 to 1.21.4 wrap the levels.
            $levels = is_array($levels) && is_array($levels['levels'] ?? null) ? $levels['levels'] : $levels;
            foreach (is_array($levels) ? $levels : [] as $id => $level) {
                if (is_int($level)) {
                    $found[(string) $id] = $level;
                }
            }
        }
        foreach (['Enchantments', 'StoredEnchantments'] as $key) {
            foreach (self::list($tag[$key] ?? null) as $enchantment) {
                if (is_string($enchantment['id'] ?? null)) {
                    $found[$enchantment['id']] = (int) ($enchantment['lvl'] ?? 1);
                }
            }
        }

        return $found;
    }

    /** Text of a chat component without its formatting. It is stored as NBT or as JSON text. */
    private static function plain(mixed $component, int $depth = 0): string
    {
        if ($depth > 20) {
            return '';
        }
        if (is_string($component)) {
            $json = in_array($component[0] ?? '', ['{', '[', '"'], true) ? json_decode($component, true) : null;

            return $json === null ? $component : self::plain($json, $depth + 1);
        }
        if (!is_array($component)) {
            return is_scalar($component) ? (string) $component : '';
        }
        if (array_is_list($component)) {
            return implode('', array_map(static fn (mixed $part): string => self::plain($part, $depth + 1), $component));
        }
        $text = $component['text'] ?? $component['fallback'] ?? $component['translate'] ?? $component[''] ?? '';

        return (is_string($text) ? $text : '') . (is_array($component['extra'] ?? null) ? self::plain($component['extra'], $depth + 1) : '');
    }

    private static function dimension(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            $value === -1 => 'minecraft:the_nether',
            $value === 1 => 'minecraft:the_end',
            default => 'minecraft:overworld',
        };
    }

    private static function seconds(mixed $milliseconds): ?int
    {
        return is_int($milliseconds) && $milliseconds > 0 ? intdiv($milliseconds, 1000) : null;
    }

    private static function list(mixed $value, bool $compounds = true): array
    {
        $value = is_array($value) ? array_slice(array_values($value), 0, self::MAX_ITEMS) : [];

        return $compounds ? array_filter($value, 'is_array') : $value;
    }
}
