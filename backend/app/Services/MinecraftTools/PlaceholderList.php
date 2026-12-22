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

use App\Cache\Cache;
use GuzzleHttp\Client;

/** The public placeholder list from the PlaceholderAPI wiki. */
final class PlaceholderList
{
    private const URL = 'https://raw.githubusercontent.com/wiki/PlaceholderAPI/PlaceholderAPI/Placeholders.md';
    private const CACHE = 'mctools:placeholders';

    public static function get(): array
    {
        $cached = Cache::get(self::CACHE);
        if (is_array($cached)) {
            return $cached;
        }
        $list = self::parse((string) (new Client(['timeout' => 20]))->get(self::URL)->getBody());
        if ($list === []) {
            throw new \RuntimeException('The placeholder list has an unknown format');
        }
        Cache::put(self::CACHE, $list, 1440);

        return $list;
    }

    /** @return list<array{name: string, url: ?string, download: ?string, placeholders: list<array{placeholder: string, description: string}>}> */
    public static function parse(string $markdown): array
    {
        $list = [];
        $current = null;
        $inCode = false;
        foreach (preg_split('/\R/', $markdown) ?: [] as $line) {
            $text = trim($line);
            if (str_starts_with($text, '```')) {
                $inCode = !$inCode;
                continue;
            }
            // The table of contents has the same headings, but only single letters.
            if (!$inCode && preg_match('/^- #{2,4} \*\*(?:\[(.+?)\]\((.+?)\)|(.+?))\*\*/', $text, $match) === 1) {
                if ($current !== null) {
                    $list[] = $current;
                }
                $url = $match[2] ?? '';
                $current = [
                    'name' => trim(($match[1] ?? '') !== '' ? $match[1] : ($match[3] ?? '')),
                    'url' => str_starts_with($url, 'https://') ? $url : null,
                    'download' => null,
                    'placeholders' => [],
                ];
                continue;
            }
            if ($current === null) {
                continue;
            }
            if (preg_match('#/papi ecloud download ([\w.-]+)#', $text, $match) === 1) {
                $current['download'] ??= $match[1];
            } elseif ($inCode && preg_match('/^(%[^%\s][^%]*%)\s*(?:[-–|:]+\s*)?(.*)$/u', $text, $match) === 1) {
                $current['placeholders'][] = ['placeholder' => $match[1], 'description' => mb_substr(trim($match[2]), 0, 300)];
            }
        }
        if ($current !== null) {
            $list[] = $current;
        }

        return array_values(array_filter($list, static fn (array $entry): bool => $entry['placeholders'] !== []));
    }
}
