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

namespace App\Controllers\Admin;

use App\App;
use App\Chat\Activity;
use App\Chat\Spell;
use App\CloudFlare\CloudFlareRealIP;
use App\Config\ConfigInterface;
use App\Helpers\ApiResponse;
use App\Helpers\DemoCloudHelper;
use App\Services\MinecraftTools\MinecraftTools;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class MinecraftToolsController
{
    public function show(): Response
    {
        $spells = array_map(static fn (array $spell): array => [
            'id' => (int) $spell['id'],
            'name' => (string) $spell['name'],
            'minecraft' => MinecraftTools::isMinecraftJava($spell),
            'modded' => MinecraftTools::isModded($spell),
        ], Spell::getAllSpells());

        return ApiResponse::success([
            'settings' => MinecraftTools::settings(),
            'spells' => $spells,
            'providers' => array_filter(array_map(
                static fn (string $tool): array => MinecraftTools::sources($tool),
                array_combine($tools = array_keys(MinecraftTools::defaults()), $tools),
            )),
            // The key itself never leaves the server.
            'curseforge_key_set' => MinecraftTools::curseForgeKey() !== '',
            'legacy_addons' => array_values(array_filter(
                MinecraftTools::LEGACY_ADDONS,
                static fn (string $addon): bool => defined('APP_ADDONS_DIR') && is_dir(APP_ADDONS_DIR . '/' . $addon),
            )),
        ]);
    }

    public function update(Request $request, string $tool): Response
    {
        if (DemoCloudHelper::isBlocked()) {
            return DemoCloudHelper::denyResponse();
        }
        $body = json_decode($request->getContent(), true);
        $settings = MinecraftTools::settings();
        $normalized = isset($settings[$tool]) ? MinecraftTools::normalize($tool, $body) : null;
        $key = is_array($body) ? ($body['curseforge_api_key'] ?? null) : null;
        if ($normalized === null || ($key !== null && (!is_string($key) || strlen($key) > 255))) {
            return ApiResponse::error('Check the settings and try again', 'MINECRAFT_TOOLS_INVALID', 422);
        }
        if ($normalized['spell_mode'] === 'selected' && $normalized['spell_ids'] === []) {
            return ApiResponse::error('Select at least one spell', 'MINECRAFT_TOOLS_NO_SPELLS', 422);
        }

        $config = App::getInstance(true)->getConfig();
        $settings[$tool] = $normalized;
        if (!$config->setSetting(ConfigInterface::SERVER_MINECRAFT_TOOLS, json_encode($settings, JSON_THROW_ON_ERROR))
            || (MinecraftTools::sources($tool) !== [] && $key !== null
                && !$config->setSetting(ConfigInterface::SERVER_MINECRAFT_CURSEFORGE_KEY, trim($key)))) {
            return ApiResponse::error('Could not save the settings', 'MINECRAFT_TOOLS_SAVE_FAILED', 500);
        }
        $user = $request->attributes->get('user');
        Activity::createActivity([
            'user_uuid' => $user['uuid'] ?? null,
            'name' => 'update_minecraft_tools',
            'context' => 'Updated the Minecraft tool settings: ' . $tool,
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        return ApiResponse::success([
            'settings' => $settings,
            'curseforge_key_set' => MinecraftTools::curseForgeKey() !== '',
        ]);
    }
}
