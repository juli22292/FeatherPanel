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
use App\Chat\Database;
use App\Config\ConfigFactory;
use App\Config\ConfigInterface;

/**
 * Issuer mode for the panel operator's own panel.
 *
 * Every panel runs the same release, so issuing is unlocked only by storing the
 * private license key (the content of license.key from deploy/signing/fp-keys.py)
 * in this panel. It is accepted only when it matches PanelLicense::PUBLIC_KEY, so a
 * customer panel can never issue keys. The same key file on the operator's PC stays
 * a working backup: fp-keys.py issues signed licenses this panel accepts for activation.
 *
 * Customers get a short key. It is derived from the private key and the key ID, so it is
 * stored nowhere and also exists for keys issued before 1.6.2.6. Only this panel can turn
 * it into the signed license (see LicenseActivation).
 *
 * Revoking marks a key in this panel's list and, when a GitHub token is stored,
 * adds it to revoked.json on the main branch, which every panel fetches hourly.
 */
final class LicenseIssuer
{
    public const REPOSITORY = 'juli22292/FeatherPanel';
    public const REVOCATION_PATH = 'backend/app/Services/License/revoked.json';
    private const BRANCH = 'main';
    private const SHORT_ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    private const MAX_LABEL = 80;
    private const MAX_DAYS = 36500;

    public static function isEnabled(): bool
    {
        return self::seed() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function status(): array
    {
        return [
            'enabled' => self::isEnabled(),
            'public_key_configured' => PanelLicense::publicKeyHex() !== null,
            'github_configured' => self::githubToken() !== null,
            'control_configured' => self::controlTokenHash() !== '',
            'issued' => self::isEnabled() ? array_reverse(self::visible()) : [],
        ];
    }

    /**
     * Store the private key. Returns false when it is not the key that matches this release.
     */
    public static function setSigningKey(string $hex): bool
    {
        $hex = strtolower(trim($hex));
        $public = PanelLicense::publicKeyHex();
        if ($public === null || preg_match('/^[0-9a-f]{64}$/', $hex) !== 1) {
            return false;
        }
        $pair = sodium_crypto_sign_seed_keypair((string) hex2bin($hex));
        if (!hash_equals($public, bin2hex(sodium_crypto_sign_publickey($pair)))) {
            return false;
        }

        return self::config()->setSetting(ConfigInterface::PANEL_LICENSE_SIGNING_KEY, $hex);
    }

    public static function removeSigningKey(): void
    {
        self::config()->setSetting(ConfigInterface::PANEL_LICENSE_SIGNING_KEY, null);
    }

    public static function setGithubToken(?string $token): bool
    {
        $token = $token === null ? '' : trim($token);
        if ($token !== '' && preg_match('/^[A-Za-z0-9_]{20,255}$/', $token) !== 1) {
            return false;
        }

        return self::config()->setSetting(ConfigInterface::PANEL_LICENSE_GITHUB_TOKEN, $token === '' ? null : $token);
    }

    /**
     * Issue a key for an installation. Returns null when issuing is not enabled.
     *
     * @return array{key: string, entry: array<string, mixed>}|null
     */
    public static function issue(string $installation, ?string $label, ?int $days): ?array
    {
        return self::issueUntil($installation, $label, $days !== null && $days > 0 ? time() + min($days, self::MAX_DAYS) * 86400 : null);
    }

    /**
     * Issue a key that ends at a fixed time (null: never). The newest key of an installation
     * replaces the older ones: the panel receives it with its next report.
     *
     * @return array{key: string, entry: array<string, mixed>}|null
     */
    public static function issueUntil(string $installation, ?string $label, ?int $expiresAt): ?array
    {
        $seed = self::seed();
        $installation = strtoupper(trim($installation));
        if ($seed === null || !PanelLicense::isInstallationId($installation)) {
            return null;
        }
        $label = $label === null ? '' : trim($label);
        $now = time();
        $payload = ['v' => 1, 'kid' => bin2hex(random_bytes(8)), 'iid' => $installation, 'iat' => $now];
        if ($label !== '') {
            $payload['lbl'] = mb_substr($label, 0, self::MAX_LABEL);
        }
        if ($expiresAt !== null) {
            $payload['exp'] = min($expiresAt, $now + self::MAX_DAYS * 86400);
        }
        $license = self::signWith($seed, 'FP1', $payload);

        $entry = [
            'kid' => $payload['kid'],
            'installation_id' => $installation,
            'label' => $payload['lbl'] ?? null,
            'issued_at' => $now,
            'expires_at' => $payload['exp'] ?? null,
            'revoked_at' => null,
        ];
        self::changeIssued(static fn (array $issued): array => [...$issued, $entry]);
        Database::getPdoConnection()->prepare('INSERT INTO featherpanel_license_keys (kid, token) VALUES (?, ?)')
            ->execute([$entry['kid'], App::getInstance(true)->encryptValue($license)]);

        return ['key' => self::shortKey($seed, $entry['kid']), 'entry' => $entry];
    }

    /**
     * Exchange an activation key for the signed license of an installation.
     *
     * @return array{license: ?string, reason: ?string}
     */
    public static function redeem(string $key, string $installation): array
    {
        $seed = self::seed();
        $refuse = static fn (string $reason): array => ['license' => null, 'reason' => $reason];
        if ($seed === null) {
            return $refuse('invalid');
        }

        if (!LicenseActivation::isShortKey($key)) {
            // Signed keys from before 1.6.2.6 and from fp-keys.py.
            $status = PanelLicense::inspect($key, $installation);
            if ($status['type'] !== 'signed') {
                return $refuse('invalid');
            }
            if (!$status['valid']) {
                return $refuse((string) $status['reason']);
            }

            return self::isRevoked((string) $status['key_id']) ? $refuse('revoked') : ['license' => $key, 'reason' => null];
        }

        foreach (self::issued() as $entry) {
            if (!hash_equals(self::shortKey($seed, $entry['kid']), $key)) {
                continue;
            }
            if ($entry['installation_id'] !== $installation) {
                return $refuse('other_installation');
            }
            if (self::isRevoked($entry['kid'])) {
                return $refuse('revoked');
            }
            if ($entry['expires_at'] !== null && $entry['expires_at'] <= time()) {
                return $refuse('expired');
            }
            $payload = ['v' => 1, 'kid' => $entry['kid'], 'iid' => $installation, 'iat' => $entry['issued_at']];
            if (is_string($entry['label'] ?? null) && $entry['label'] !== '') {
                $payload['lbl'] = $entry['label'];
            }
            if ($entry['expires_at'] !== null) {
                $payload['exp'] = $entry['expires_at'];
            }

            return ['license' => self::signWith($seed, 'FP1', $payload), 'reason' => null];
        }

        return $refuse('invalid');
    }

    /** Revoked here or in the public list. The own list counts because the public one only knows published revocations. */
    public static function isRevoked(string $kid): bool
    {
        foreach (self::issued() as $entry) {
            if ($entry['kid'] === $kid && $entry['revoked_at'] !== null) {
                return true;
            }
        }

        return in_array($kid, PanelLicense::revokedKeyIds(), true);
    }

    /**
     * Remove a revoked key from every list. Only its ID, installation and dates stay behind so that
     * the revocation keeps working; name, note, license and the reports of the panel are deleted.
     *
     * @return bool|null null when the key is unknown, false when it is not revoked
     */
    public static function delete(string $kid): ?bool
    {
        $entry = self::find($kid);
        if ($entry === null) {
            return null;
        }
        if ($entry['revoked_at'] === null) {
            return false;
        }
        self::update($kid, static fn (array $entry): array => array_merge($entry, ['label' => null, 'deleted_at' => $entry['deleted_at'] ?? time()]));
        Database::getPdoConnection()->prepare('DELETE FROM featherpanel_license_keys WHERE kid = ?')->execute([$kid]);
        if (!in_array($entry['installation_id'], array_column(self::visible(), 'installation_id'), true)) {
            LicensePanels::forget($entry['installation_id']);
        }

        return true;
    }

    /** @return array<string, mixed>|null */
    public static function find(string $kid): ?array
    {
        foreach (self::issued() as $entry) {
            if ($entry['kid'] === $kid) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Revoke a key issued here.
     *
     * @return array{found: bool, published: bool, error: ?string}
     */
    public static function revoke(string $kid): array
    {
        $kid = strtolower(trim($kid));
        if (!self::update($kid, static fn (array $entry): array => array_merge($entry, ['revoked_at' => $entry['revoked_at'] ?? time()]))) {
            return ['found' => false, 'published' => false, 'error' => null];
        }

        // This panel honours the revocation immediately, independent of GitHub.
        $config = self::config();
        $local = PanelLicense::parseRevocationList((string) $config->getSetting(ConfigInterface::PANEL_LICENSE_REVOKED, '')) ?? [];
        if (!in_array($kid, $local, true)) {
            $local[] = $kid;
            $config->setSetting(ConfigInterface::PANEL_LICENSE_REVOKED, (string) json_encode($local));
        }
        PanelLicense::resetCache();

        $token = self::githubToken();
        if ($token === null) {
            return ['found' => true, 'published' => false, 'error' => null];
        }
        $error = self::publishRevocation($token, $kid);

        return ['found' => true, 'published' => $error === null, 'error' => $error];
    }

    /** Name and note are only shown to the operator; the name inside an issued key does not change. */
    public static function describe(string $kid, string $label, string $note): bool
    {
        if (!self::update($kid, static fn (array $entry): array => array_merge($entry, ['label' => mb_substr($label, 0, self::MAX_LABEL)]))) {
            return false;
        }
        Database::getPdoConnection()->prepare('INSERT INTO featherpanel_license_keys (kid, note) VALUES (?, ?) ON DUPLICATE KEY UPDATE note = VALUES(note)')
            ->execute([$kid, mb_substr($note, 0, 500)]);

        return true;
    }

    /**
     * Signed licenses and notes by key ID.
     *
     * @return array<string, array{key: ?string, note: string}>
     */
    public static function keys(): array
    {
        $keys = [];
        foreach (Database::getPdoConnection()->query('SELECT kid, token, note FROM featherpanel_license_keys')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $keys[$row['kid']] = [
                'key' => $row['token'] === null ? null : App::getInstance(true)->decryptValue($row['token']),
                'note' => $row['note'],
            ];
        }

        return $keys;
    }

    /**
     * Sign a document with the license key, or null when issuing is not enabled.
     *
     * @param array<string, mixed> $payload
     */
    public static function sign(string $prefix, array $payload): ?string
    {
        $seed = self::seed();

        return $seed === null ? null : self::signWith($seed, $prefix, $payload);
    }

    /** Create the access token of the Admin Control Center; only its hash is stored, an older token stops working. */
    public static function createControlToken(): string
    {
        $token = 'fpc_' . bin2hex(random_bytes(32));
        self::config()->setSetting(ConfigInterface::PANEL_LICENSE_CONTROL_TOKEN, hash('sha256', $token));

        return $token;
    }

    public static function removeControlToken(): void
    {
        self::config()->setSetting(ConfigInterface::PANEL_LICENSE_CONTROL_TOKEN, null);
    }

    public static function isControlToken(string $token): bool
    {
        $hash = self::controlTokenHash();

        return $hash !== '' && hash_equals($hash, hash('sha256', $token));
    }

    /**
     * The issued keys without the deleted ones.
     *
     * @return list<array<string, mixed>>
     */
    public static function visible(): array
    {
        return array_values(array_filter(self::issued(), static fn (array $entry): bool => ($entry['deleted_at'] ?? null) === null));
    }

    /**
     * Every key ever issued here, including deleted ones.
     *
     * @return list<array<string, mixed>>
     */
    public static function issued(): array
    {
        $data = json_decode((string) self::config()->getSetting(ConfigInterface::PANEL_LICENSE_ISSUED, '[]'), true);
        if (!is_array($data)) {
            return [];
        }
        $entries = [];
        foreach ($data as $entry) {
            if (is_array($entry) && is_string($entry['kid'] ?? null)) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * Add the key ID to revoked.json on the main branch. Returns an error message or null.
     */
    private static function publishRevocation(string $token, string $kid): ?string
    {
        $url = 'https://api.github.com/repos/' . self::REPOSITORY . '/contents/' . self::REVOCATION_PATH;
        [$code, $current] = self::github('GET', $url . '?ref=' . self::BRANCH, $token);
        if ($code !== 200 || !is_array($current) || !is_string($current['sha'] ?? null) || !is_string($current['content'] ?? null)) {
            return $code === 401 || $code === 403 || $code === 404 ? 'github_access_denied' : 'github_unavailable';
        }
        $document = json_decode((string) base64_decode(str_replace("\n", '', $current['content'])), true);
        if (!is_array($document)) {
            $document = [];
        }
        $revoked = PanelLicense::parseRevocationList((string) json_encode($document)) ?? [];
        if (in_array($kid, $revoked, true)) {
            return null;
        }
        $revoked[] = $kid;
        $document['revoked'] = $revoked;
        $content = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

        [$code] = self::github('PUT', $url, $token, [
            'message' => 'Revoke activation key ' . $kid,
            'content' => base64_encode($content),
            'sha' => $current['sha'],
            'branch' => self::BRANCH,
        ]);
        if ($code === 200 || $code === 201) {
            return null;
        }

        return $code === 401 || $code === 403 || $code === 404 ? 'github_access_denied' : 'github_unavailable';
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array{0: int, 1: mixed}
     */
    private static function github(string $method, string $url, string $token, ?array $body = null): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return [0, null];
        }
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => [
                'Accept: application/vnd.github+json',
                'Authorization: Bearer ' . $token,
                'X-GitHub-Api-Version: 2022-11-28',
                'User-Agent: ServerPanel-License',
                'Content-Type: application/json',
            ],
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($body);
        }
        curl_setopt_array($handle, $options);
        $response = curl_exec($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        return [$code, is_string($response) ? json_decode($response, true) : null];
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $change */
    private static function update(string $kid, callable $change): bool
    {
        $found = false;
        self::changeIssued(static function (array $issued) use ($kid, $change, &$found): array {
            foreach ($issued as $index => $entry) {
                if ($entry['kid'] === $kid) {
                    $found = true;
                    $issued[$index] = $change($entry);
                }
            }

            return $issued;
        });

        return $found;
    }

    /**
     * Panel and Control Center may change the list at the same time, so it is read and written under a lock.
     *
     * @param callable(list<array<string, mixed>>): array<int, array<string, mixed>> $change
     */
    private static function changeIssued(callable $change): void
    {
        $pdo = Database::getPdoConnection();
        if ((int) $pdo->query("SELECT GET_LOCK('featherpanel_license_issued', 10)")->fetchColumn() !== 1) {
            throw new \RuntimeException('The list of issued keys is busy');
        }
        try {
            ConfigFactory::resetRequestCache();
            self::config()->setSetting(ConfigInterface::PANEL_LICENSE_ISSUED, (string) json_encode(array_values($change(self::issued()))));
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('featherpanel_license_issued')")->fetchColumn();
        }
    }

    /** @param array<string, mixed> $payload */
    private static function signWith(string $seed, string $prefix, array $payload): string
    {
        $signed = $prefix . '.' . self::base64Url((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed));
        $token = $signed . '.' . self::base64Url(sodium_crypto_sign_detached($signed, $secret));
        sodium_memzero($secret);

        return $token;
    }

    private static function shortKey(string $seed, string $kid): string
    {
        $key = LicenseActivation::KEY_PREFIX;
        $length = LicenseActivation::KEY_LENGTH - strlen($key);
        foreach (str_split(substr(hash_hmac('sha256', 'activation-key:' . $kid, $seed, true), 0, $length)) as $byte) {
            $key .= self::SHORT_ALPHABET[ord($byte) % 62];
        }

        return $key;
    }

    private static function controlTokenHash(): string
    {
        return trim((string) self::config()->getSetting(ConfigInterface::PANEL_LICENSE_CONTROL_TOKEN, ''));
    }

    private static function seed(): ?string
    {
        $hex = strtolower(trim((string) self::config()->getSetting(ConfigInterface::PANEL_LICENSE_SIGNING_KEY, '')));
        $public = PanelLicense::publicKeyHex();
        if ($public === null || preg_match('/^[0-9a-f]{64}$/', $hex) !== 1) {
            return null;
        }
        $seed = (string) hex2bin($hex);
        // A key that no longer matches this release (e.g. after a key change) disables issuing.
        if (!hash_equals($public, bin2hex(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed))))) {
            return null;
        }

        return $seed;
    }

    private static function githubToken(): ?string
    {
        $token = trim((string) self::config()->getSetting(ConfigInterface::PANEL_LICENSE_GITHUB_TOKEN, ''));

        return $token === '' ? null : $token;
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function config(): ConfigFactory
    {
        return App::getInstance(true)->getConfig();
    }
}
