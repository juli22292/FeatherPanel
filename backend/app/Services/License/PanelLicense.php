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

namespace App\Services\License;

use App\App;
use App\Config\ConfigInterface;

/**
 * Activation gate for this ServerPanel fork.
 *
 * Every installation has a random installation ID. The provider's panel issues a short
 * activation key (sp_a_...) for that ID. Entering it asks the provider's panel once
 * (LicenseActivation), which answers with the signed license stored here: it carries the
 * ID, an optional label and expiry, and an Ed25519 signature. The panel ships only the
 * public key, so it can check a license but never create one, and it needs nobody to be
 * reachable after the activation.
 *
 * A key can be revoked by adding its key ID to revoked.json in this folder. The
 * list ships with every release and is refreshed from GitHub by a cron job, so a
 * revocation reaches running panels without an update.
 *
 * The shared key of 1.5.7.7 stays valid as a "legacy" key where it is already stored, but
 * it can no longer be entered; adding "legacy" to the revocation list ends it.
 */
final class PanelLicense
{
    /** Ed25519 public key (hex) that signs per-installation activation keys. */
    public const PUBLIC_KEY = 'e048965ce50ee289a1dbed4b10eae34754eacb7e3b49f107518595d4737ab41e';

    public const LEGACY_KEY_ID = 'legacy';

    public const REVOCATION_URL = 'https://raw.githubusercontent.com/juli22292/FeatherPanel/main/backend/app/Services/License/revoked.json';

    /** SHA-256 of the shared 1.5.7.7 activation key. */
    private const LEGACY_KEY_HASH = '4cb682270822dee1ab9fbdea516c03c7b5700734f71afdad630c1016a8cb8df5';

    private const LEGACY_KEY_LENGTH = 32;

    private const TOKEN_PREFIX = 'FP1';

    private const MAX_TOKEN_LENGTH = 2048;

    private const INSTALLATION_PATTERN = '/^FP-[0-9A-F]{4}(?:-[0-9A-F]{4}){3}$/';

    /** isValid() runs on every API request; long-running workers re-check after this many seconds. */
    private const CACHE_SECONDS = 30;

    /** @var array{at: float, key: string, status: array<string, mixed>}|null */
    private static ?array $cache = null;

    /** Replaces PUBLIC_KEY in unit tests only. */
    private static ?string $testPublicKey = null;

    public static function isValid(): bool
    {
        $key = self::storedKey();
        if (self::$cache !== null && self::$cache['key'] === $key && microtime(true) - self::$cache['at'] < self::CACHE_SECONDS) {
            return (bool) self::$cache['status']['valid'];
        }

        $status = self::inspect($key, self::installationId());
        self::$cache = ['at' => microtime(true), 'key' => $key, 'status' => $status];

        return (bool) $status['valid'];
    }

    /**
     * Status of the stored key, safe to show to an administrator (never contains the key).
     *
     * @return array<string, mixed>
     */
    public static function status(): array
    {
        $installation = self::installationId();
        $status = self::inspect(self::storedKey(), $installation);
        $status['installation_id'] = $installation;
        $status['signed_keys_available'] = self::publicKey() !== null;

        return $status;
    }

    public static function storedKey(): string
    {
        $value = App::getInstance(true)->getConfig()->getSetting(ConfigInterface::PANEL_LICENSE_KEY, '');

        return is_string($value) ? trim($value) : '';
    }

    /**
     * The random ID of this installation, created on first use.
     */
    public static function installationId(): string
    {
        $config = App::getInstance(true)->getConfig();
        $value = strtoupper(trim((string) $config->getSetting(ConfigInterface::PANEL_INSTALLATION_ID, '')));
        if (preg_match(self::INSTALLATION_PATTERN, $value) === 1) {
            return $value;
        }

        $value = 'FP-' . implode('-', str_split(strtoupper(bin2hex(random_bytes(8))), 4));
        $config->setSetting(ConfigInterface::PANEL_INSTALLATION_ID, $value);

        return $value;
    }

    /**
     * Check a key for an installation without storing it.
     *
     * @return array{valid: bool, type: string, reason: ?string, key_id: ?string, label: ?string, issued_at: ?int, expires_at: ?int}
     */
    public static function inspect(string $key, string $installation): array
    {
        $result = ['valid' => false, 'type' => 'none', 'reason' => 'missing', 'key_id' => null, 'label' => null, 'issued_at' => null, 'expires_at' => null];
        $key = trim($key);
        if ($key === '') {
            return $result;
        }

        if (strlen($key) === self::LEGACY_KEY_LENGTH && hash_equals(self::LEGACY_KEY_HASH, hash('sha256', $key))) {
            $result = array_merge($result, ['type' => 'legacy', 'key_id' => self::LEGACY_KEY_ID, 'reason' => null]);
            if (self::isRevoked(self::LEGACY_KEY_ID)) {
                $result['reason'] = 'revoked';

                return $result;
            }
            $result['valid'] = true;

            return $result;
        }

        $payload = self::verifySignedKey($key);
        if ($payload === null) {
            $result['reason'] = 'invalid';

            return $result;
        }

        $result = array_merge($result, [
            'type' => 'signed',
            'reason' => null,
            'key_id' => $payload['kid'],
            'label' => $payload['lbl'],
            'issued_at' => $payload['iat'],
            'expires_at' => $payload['exp'],
        ]);
        if (!hash_equals($installation, $payload['iid'])) {
            $result['reason'] = 'other_installation';
        } elseif ($payload['exp'] !== null && $payload['exp'] < time()) {
            $result['reason'] = 'expired';
        } elseif (self::isRevoked($payload['kid'])) {
            $result['reason'] = 'revoked';
        } else {
            $result['valid'] = true;
        }

        return $result;
    }

    /**
     * Persist a signed license that came from the provider's panel. Returns the inspection
     * result; an invalid one leaves any previously stored license untouched.
     *
     * @return array<string, mixed>
     */
    public static function store(string $key): array
    {
        $key = trim($key);
        $status = self::inspect($key, self::installationId());
        if ($status['valid']) {
            App::getInstance(true)->getConfig()->setSetting(ConfigInterface::PANEL_LICENSE_KEY, $key);
            self::$cache = null;
        }

        return $status;
    }

    /** Remove the stored key; the panel is locked until a new key is entered. */
    public static function deactivate(): void
    {
        App::getInstance(true)->getConfig()->setSetting(ConfigInterface::PANEL_LICENSE_KEY, null);
        self::$cache = null;
    }

    /**
     * Revoked key IDs: the list shipped with this release plus the last list fetched from GitHub.
     *
     * @return list<string>
     */
    public static function revokedKeyIds(): array
    {
        $shipped = self::parseRevocationList((string) @file_get_contents(__DIR__ . '/revoked.json'));
        $fetched = self::parseRevocationList((string) App::getInstance(true)->getConfig()->getSetting(ConfigInterface::PANEL_LICENSE_REVOKED, ''));

        return array_values(array_unique(array_merge($shipped ?? [], $fetched ?? [], LicenseReport::revokedKeyIds())));
    }

    /**
     * Fetch the current revocation list and the report address from GitHub. A failed fetch keeps the last ones.
     */
    public static function refreshRevocations(): bool
    {
        $handle = curl_init(self::REVOCATION_URL);
        if ($handle === false) {
            return false;
        }
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => 'ServerPanel-License',
        ]);
        $body = curl_exec($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if (!is_string($body) || $code !== 200 || strlen($body) > 256 * 1024) {
            return false;
        }

        $ids = self::parseRevocationList($body);
        if ($ids === null) {
            return false;
        }
        $config = App::getInstance(true)->getConfig();
        $config->setSetting(ConfigInterface::PANEL_LICENSE_REVOKED, json_encode($ids));
        $config->setSetting(ConfigInterface::PANEL_LICENSE_REPORT_URL, self::parseReportUrl($body));
        self::$cache = null;

        return true;
    }

    /**
     * Accepts {"revoked": ["kid", ...]} or a plain list; entries may be strings or {"kid": "..."}.
     *
     * @return list<string>|null null when the document is not a revocation list
     */
    public static function parseRevocationList(string $json): ?array
    {
        if (trim($json) === '') {
            return null;
        }
        $data = json_decode($json, true);
        if (is_array($data) && array_key_exists('revoked', $data)) {
            $data = $data['revoked'];
        }
        if (!is_array($data) || !array_is_list($data)) {
            return null;
        }

        $ids = [];
        foreach ($data as $entry) {
            $id = is_array($entry) ? ($entry['kid'] ?? null) : $entry;
            if (is_string($id) && preg_match('/^(?:[0-9a-f]{16}|legacy)$/', strtolower(trim($id))) === 1) {
                $ids[] = strtolower(trim($id));
            }
        }

        return array_values(array_unique($ids));
    }

    /** The https address in {"report_url": "https://..."} without a trailing slash, or null. */
    public static function parseReportUrl(string $json): ?string
    {
        $data = json_decode($json, true);
        $url = is_array($data) && is_string($data['report_url'] ?? null) ? $data['report_url'] : '';

        return preg_match('#^https://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::\d{1,5})?$#Di', $url) === 1 ? $url : null;
    }

    /** Address of the panel that issues the keys: the last one fetched from GitHub, else the one shipped with this release. */
    public static function providerUrl(): ?string
    {
        $url = trim((string) App::getInstance(true)->getConfig()->getSetting(ConfigInterface::PANEL_LICENSE_REPORT_URL, ''));

        return $url !== '' ? $url : self::parseReportUrl((string) @file_get_contents(__DIR__ . '/revoked.json'));
    }

    /** Forget the cached validity (tests and after configuration changes). */
    public static function resetCache(): void
    {
        self::$cache = null;
    }

    /** Unit tests sign keys with their own key pair. */
    public static function overridePublicKeyForTests(?string $hex): void
    {
        self::$testPublicKey = $hex;
        self::$cache = null;
    }

    /** The public key activation keys are checked against, or null when none is configured. */
    public static function publicKeyHex(): ?string
    {
        $key = self::publicKey();

        return $key === null ? null : bin2hex($key);
    }

    /** Whether a string is a well-formed installation ID. */
    public static function isInstallationId(string $value): bool
    {
        return preg_match(self::INSTALLATION_PATTERN, $value) === 1;
    }

    /**
     * Payload of a "PREFIX.payload.signature" token signed with the license key, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function verifySigned(string $token, string $prefix): ?array
    {
        $public = self::publicKey();
        $parts = explode('.', $token);
        if ($public === null || count($parts) !== 3 || $parts[0] !== $prefix) {
            return null;
        }
        $signature = self::base64UrlDecode($parts[2]);
        $json = self::base64UrlDecode($parts[1]);
        if ($signature === null || $json === null || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($signature, $parts[0] . '.' . $parts[1], $public)) {
            return null;
        }
        $payload = json_decode($json, true);

        return is_array($payload) ? $payload : null;
    }

    private static function isRevoked(string $keyId): bool
    {
        return in_array(strtolower($keyId), self::revokedKeyIds(), true);
    }

    private static function publicKey(): ?string
    {
        $hex = self::$testPublicKey ?? (string) self::PUBLIC_KEY;
        if (preg_match('/^[0-9a-f]{64}$/', $hex) !== 1) {
            return null;
        }

        return (string) hex2bin($hex);
    }

    /**
     * @return array{kid: string, iid: string, lbl: ?string, iat: ?int, exp: ?int}|null
     */
    private static function verifySignedKey(string $key): ?array
    {
        $payload = strlen($key) > self::MAX_TOKEN_LENGTH ? null : self::verifySigned($key, self::TOKEN_PREFIX);
        if ($payload === null || ($payload['v'] ?? null) !== 1
            || !is_string($payload['kid'] ?? null) || preg_match('/^[0-9a-f]{16}$/', $payload['kid']) !== 1
            || !is_string($payload['iid'] ?? null) || preg_match(self::INSTALLATION_PATTERN, $payload['iid']) !== 1) {
            return null;
        }

        return [
            'kid' => $payload['kid'],
            'iid' => $payload['iid'],
            'lbl' => is_string($payload['lbl'] ?? null) ? mb_substr($payload['lbl'], 0, 80) : null,
            'iat' => is_int($payload['iat'] ?? null) ? $payload['iat'] : null,
            'exp' => is_int($payload['exp'] ?? null) ? $payload['exp'] : null,
        ];
    }

    private static function base64UrlDecode(string $value): ?string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            return null;
        }
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);

        return $decoded === false ? null : $decoded;
    }
}
