<?php


declare(strict_types=1);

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

namespace App\Services\Updates;

use App\App;

/**
 * Connection from the panel to the host updater of this fork (deploy/fork-updater/updater.py).
 */
final class ForkUpdater
{
    public const REPOSITORY = 'juli22292/FeatherPanel';

    /**
     * @param array<string, mixed>|null $payload null sends a GET request
     *
     * @return array{0: int, 1: array<string, mixed>} HTTP status (503 when there is no updater) and answer
     */
    public static function call(string $path, ?array $payload = null): array
    {
        $token = trim((string) App::env('DOCKER_UPDATER_TOKEN', ''));
        if (trim((string) getenv('UPDATE_REPOSITORY')) !== self::REPOSITORY || $token === '' || self::health() === null) {
            return [503, []];
        }
        $options = [
            'method' => $payload === null ? 'GET' : 'POST',
            'header' => [
                'Content-Type: application/json',
                'X-Featherpanel-Update-Token: ' . $token,
            ],
            'timeout' => 5,
            'ignore_errors' => true,
            'follow_location' => 0,
        ];
        if ($payload !== null) {
            $options['content'] = json_encode($payload, JSON_THROW_ON_ERROR);
        }
        $body = @file_get_contents(self::base() . $path, false, stream_context_create(['http' => $options]), 0, 1048576);
        $response = is_string($body) ? json_decode($body, true) : null;
        $status = preg_match('/\s(\d{3})(?:\s|$)/', $http_response_header[0] ?? '', $match) === 1 ? (int) $match[1] : 0;

        return [$status, is_array($response) ? $response : []];
    }

    /**
     * What the updater of this fork says about itself, or null when it is not there.
     *
     * @return array<string, mixed>|null
     */
    public static function health(): ?array
    {
        $base = self::base();
        if ($base === null) {
            return null;
        }
        $response = @file_get_contents($base . '/health', false, stream_context_create([
            'http' => ['timeout' => 3, 'ignore_errors' => false, 'follow_location' => 0],
        ]));
        $health = is_string($response) ? json_decode($response, true) : null;

        return is_array($health)
            && ($health['service'] ?? null) === 'featherpanel-fork-updater'
            && ($health['protocol'] ?? null) === 1
            && ($health['repository'] ?? null) === self::REPOSITORY ? $health : null;
    }

    private static function base(): ?string
    {
        $url = trim((string) App::env('DOCKER_UPDATER_URL', ''));

        return preg_match('#^(http://host\.docker\.internal:\d{1,5})/update$#D', $url, $match) === 1 ? $match[1] : null;
    }
}
