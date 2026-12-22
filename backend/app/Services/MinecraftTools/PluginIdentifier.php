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

use App\App;
use App\Services\MinecraftTools\Providers\PluginProvider;
use App\Services\MinecraftTools\Providers\HangarPluginService;
use App\Services\MinecraftTools\Providers\ModrinthPluginService;
use App\Services\MinecraftTools\Providers\SpigotMCPluginService;

/** Finds out what a plugin file from the server is, and whether it is published anywhere. */
class PluginIdentifier
{
    /** The exact file is published: its version is known and can be updated. */
    public const MANAGED = 'managed';
    /** A plugin with this name is published, but this exact file was not found. */
    public const LISTED = 'listed';
    public const CLOSED = 'closed';
    /** A plugin site did not answer, so nothing can be said yet. */
    public const UNKNOWN = 'unknown';

    private const DESCRIPTIONS = ['paper-plugin.yml', 'plugin.yml', 'bungee.yml', 'velocity-plugin.json'];

    /** @return array{status: string, name: ?string, version_name: ?string, provider: ?string, plugin_id: ?string, version_id: ?string, url: ?string} */
    public static function identify(string $jar): array
    {
        $about = self::describe($jar);
        $result = [
            'status' => self::CLOSED,
            'name' => $about['name'],
            'version_name' => $about['version'],
            'provider' => null,
            'plugin_id' => null,
            'version_id' => null,
            'url' => null,
        ];
        $modrinth = new ModrinthPluginService();
        $hangar = new HangarPluginService();
        $complete = true;

        foreach ([
            static fn (): ?array => $modrinth->findByHash(sha1($jar)),
            static fn (): ?array => $hangar->findByHash(hash('sha256', $jar)),
        ] as $lookup) {
            $found = self::attempt($lookup, $complete);
            if ($found !== null) {
                return [...$result, ...$found, 'status' => isset($found['version_id']) ? self::MANAGED : self::LISTED];
            }
        }

        $wanted = self::comparable((string) $about['name']);
        if (strlen($wanted) >= 4) {
            foreach ([
                PluginProvider::Modrinth->value => $modrinth,
                PluginProvider::Hangar->value => $hangar,
                PluginProvider::SpigotMC->value => new SpigotMCPluginService(),
            ] as $provider => $service) {
                $hits = self::attempt(static fn (): array => $service->search(['searchQuery' => $about['name'], 'pageSize' => 10, 'page' => 1])['data'], $complete);
                foreach ($hits ?? [] as $hit) {
                    if (self::comparable((string) $hit['name']) === $wanted) {
                        return [...$result, 'status' => self::LISTED, 'provider' => $provider, 'url' => $hit['url']];
                    }
                }
            }
        }

        return $complete ? $result : [...$result, 'status' => self::UNKNOWN];
    }

    /**
     * Name and version from the description file inside the jar.
     *
     * @return array{name: ?string, version: ?string}
     */
    public static function describe(string $jar): array
    {
        $about = ['name' => null, 'version' => null];
        $temp = tempnam(sys_get_temp_dir(), 'mcjar');
        if ($temp === false) {
            return $about;
        }
        $zip = new \ZipArchive();
        try {
            file_put_contents($temp, $jar);
            if ($zip->open($temp) !== true) {
                return $about;
            }
            foreach (self::DESCRIPTIONS as $file) {
                // Only the first part is read: a jar can claim any size for its files.
                $text = $zip->getFromName($file, 65536);
                if (!is_string($text)) {
                    continue;
                }
                $about = str_ends_with($file, '.json') ? self::fromJson($text) : self::fromYaml($text);
                if ($about['name'] !== null) {
                    break;
                }
            }
            $zip->close();
        } finally {
            @unlink($temp);
        }

        return $about;
    }

    private static function fromJson(string $text): array
    {
        $data = json_decode($text, true);

        return [
            'name' => self::clean(is_array($data) ? ($data['name'] ?? $data['id'] ?? null) : null),
            'version' => self::clean(is_array($data) ? ($data['version'] ?? null) : null),
        ];
    }

    private static function fromYaml(string $text): array
    {
        $read = static function (string $key) use ($text): ?string {
            if (preg_match('/^' . $key . '[ \t]*:[ \t]*(?:"([^"\r\n]*)"|\'([^\'\r\n]*)\'|([^#\r\n]*?))[ \t]*(?:#.*)?\r?$/m', $text, $match) !== 1) {
                return null;
            }

            return self::clean(end($match));
        };

        return ['name' => $read('name'), 'version' => $read('version')];
    }

    private static function clean(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $value = trim(mb_scrub((string) $value));

        return $value === '' ? null : mb_substr($value, 0, 100);
    }

    private static function comparable(string $name): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($name));
    }

    /** @param callable(): ?array $lookup */
    private static function attempt(callable $lookup, bool &$complete): ?array
    {
        try {
            return $lookup();
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Plugin lookup failed: ' . $e->getMessage());
            $complete = false;

            return null;
        }
    }
}
