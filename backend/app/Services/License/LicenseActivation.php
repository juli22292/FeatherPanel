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

/**
 * Entering an activation key. The panel that issues the keys has to confirm every key and
 * answers with the signed license for this installation. The answer is signed with the
 * license key and bound to this request, so no other server can activate a panel.
 */
final class LicenseActivation
{
    public const PATH = '/api/system/license-activate';
    public const ANSWER_PREFIX = 'FPA1';
    public const KEY_PREFIX = 'sp_a_';
    /** Including the prefix. */
    public const KEY_LENGTH = 32;
    /** Refusals of the provider's panel by error code. */
    public const REFUSALS = [
        'LICENSE_KEY_INVALID' => 'invalid',
        'LICENSE_KEY_OTHER_INSTALLATION' => 'other_installation',
        'LICENSE_KEY_EXPIRED' => 'expired',
        'LICENSE_KEY_REVOKED' => 'revoked',
    ];

    public static function isShortKey(string $key): bool
    {
        return strlen($key) === self::KEY_LENGTH && preg_match('/^' . self::KEY_PREFIX . '[0-9A-Za-z]+$/D', $key) === 1;
    }

    /**
     * Activate this panel. A refused key leaves the stored license untouched.
     *
     * @return array{valid: bool, reason: ?string} reason "unreachable": the provider's panel did not answer
     */
    public static function activate(string $key): array
    {
        $key = trim($key);
        // Anything else is a typo or a wrong paste and must not leave this panel.
        if (!self::isShortKey($key) && preg_match('/^FP1\.[\w-]{1,1900}\.[\w-]{86}$/D', $key) !== 1) {
            return ['valid' => false, 'reason' => 'invalid'];
        }
        $installation = PanelLicense::installationId();

        // The provider's own panel does not have to ask anyone.
        if (LicenseIssuer::isEnabled()) {
            $result = LicenseIssuer::redeem($key, $installation);

            return $result['license'] === null ? ['valid' => false, 'reason' => $result['reason']] : self::store($result['license']);
        }

        $url = PanelLicense::providerUrl();
        if ($url === null) {
            return ['valid' => false, 'reason' => 'unreachable'];
        }
        $nonce = bin2hex(random_bytes(16));
        [$code, $answer] = LicenseReport::post($url . self::PATH, ['installation_id' => $installation, 'key' => $key, 'nonce' => $nonce]);
        $token = $answer['data']['answer'] ?? null;
        if ($code === 200 && is_string($token)) {
            return self::accept($token, $installation, $nonce);
        }
        $error = $answer['error_code'] ?? null;

        return ['valid' => false, 'reason' => $code === 422 && is_string($error) ? self::REFUSALS[$error] ?? 'unreachable' : 'unreachable'];
    }

    /**
     * Provider side: the signed answer to a request, or the reason for a refusal.
     *
     * @param array<string, mixed> $request
     *
     * @return array{answer: ?string, reason: ?string}
     */
    public static function answer(array $request): array
    {
        $installation = $request['installation_id'] ?? null;
        $key = $request['key'] ?? null;
        $nonce = $request['nonce'] ?? null;
        if (!is_string($installation) || !PanelLicense::isInstallationId($installation) || !is_string($key)
            || !is_string($nonce) || preg_match('/^[0-9a-f]{32}$/D', $nonce) !== 1) {
            return ['answer' => null, 'reason' => 'invalid'];
        }
        $result = LicenseIssuer::redeem($key, $installation);
        if ($result['license'] === null) {
            return ['answer' => null, 'reason' => $result['reason']];
        }

        return [
            'answer' => LicenseIssuer::sign(self::ANSWER_PREFIX, ['v' => 1, 'iid' => $installation, 'nonce' => $nonce, 'key' => $result['license']]),
            'reason' => null,
        ];
    }

    /**
     * @return array{valid: bool, reason: ?string}
     */
    public static function accept(string $token, string $installation, string $nonce): array
    {
        $answer = PanelLicense::verifySigned($token, self::ANSWER_PREFIX);
        if ($answer === null || ($answer['iid'] ?? null) !== $installation || ($answer['nonce'] ?? null) !== $nonce || !is_string($answer['key'] ?? null)) {
            return ['valid' => false, 'reason' => 'unreachable'];
        }

        return self::store($answer['key']);
    }

    /** @return array{valid: bool, reason: ?string} */
    private static function store(string $license): array
    {
        $status = PanelLicense::store($license);

        return ['valid' => $status['valid'], 'reason' => $status['reason']];
    }
}
