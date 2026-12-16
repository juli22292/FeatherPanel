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

namespace App\Services\License;

use App\App;
use App\Config\ConfigInterface;

/**
 * Activation gate for this ServerPanel fork.
 *
 * The plaintext activation key is never committed. Only its SHA-256 hash is
 * shipped here; an administrator enters the key once and the backend accepts it
 * only when the hash matches. The entered key is stored so the gate stays open
 * across restarts, and every check re-derives validity from the hash.
 */
final class PanelLicense
{
    /** SHA-256 of the valid activation key. The key itself is held by the panel operator only. */
    private const KEY_HASH = '4cb682270822dee1ab9fbdea516c03c7b5700734f71afdad630c1016a8cb8df5';

    /** A key is a 32-character token; reject anything that cannot be one before hashing. */
    private const KEY_LENGTH = 32;

    public static function isValid(): bool
    {
        return self::matches(self::storedKey());
    }

    public static function storedKey(): string
    {
        $value = App::getInstance(true)->getConfig()->getSetting(ConfigInterface::PANEL_LICENSE_KEY, '');

        return is_string($value) ? trim($value) : '';
    }

    public static function matches(string $key): bool
    {
        $key = trim($key);
        if ($key === '' || strlen($key) !== self::KEY_LENGTH) {
            return false;
        }

        return hash_equals(self::KEY_HASH, hash('sha256', $key));
    }

    /**
     * Validate and persist a key. Returns true only when the key is accepted;
     * an invalid key leaves any previously stored key untouched.
     */
    public static function activate(string $key): bool
    {
        $key = trim($key);
        if (!self::matches($key)) {
            return false;
        }

        return App::getInstance(true)->getConfig()->setSetting(ConfigInterface::PANEL_LICENSE_KEY, $key);
    }
}
