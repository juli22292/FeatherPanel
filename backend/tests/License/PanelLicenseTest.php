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

use App\App;
use PHPUnit\Framework\TestCase;
use App\Config\ConfigInterface;
use App\Services\License\PanelLicense;

class PanelLicenseTest extends TestCase
{
    private string $secretKey;
    private ?string $previousKey;
    private ?string $previousRevoked;

    protected function setUp(): void
    {
        App::getInstance(false, true, true);
        $pair = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($pair);
        PanelLicense::overridePublicKeyForTests(bin2hex(sodium_crypto_sign_publickey($pair)));
        $config = App::getInstance(true)->getConfig();
        $this->previousKey = $config->getSetting(ConfigInterface::PANEL_LICENSE_KEY, null);
        $this->previousRevoked = $config->getSetting(ConfigInterface::PANEL_LICENSE_REVOKED, null);
        $config->setSetting(ConfigInterface::PANEL_LICENSE_REVOKED, null);
    }

    protected function tearDown(): void
    {
        $config = App::getInstance(true)->getConfig();
        $config->setSetting(ConfigInterface::PANEL_LICENSE_KEY, $this->previousKey);
        $config->setSetting(ConfigInterface::PANEL_LICENSE_REVOKED, $this->previousRevoked);
        PanelLicense::overridePublicKeyForTests(null);
    }

    public function testInstallationIdIsStable(): void
    {
        $id = PanelLicense::installationId();
        $this->assertMatchesRegularExpression('/^FP-[0-9A-F]{4}(-[0-9A-F]{4}){3}$/', $id);
        $this->assertSame($id, PanelLicense::installationId());
    }

    public function testSignedKeyActivatesOnlyItsInstallation(): void
    {
        $installation = PanelLicense::installationId();
        $key = $this->issue(['iid' => $installation, 'lbl' => 'Kunde GmbH']);

        $other = PanelLicense::inspect($key, 'FP-0000-0000-0000-0000');
        $this->assertFalse($other['valid']);
        $this->assertSame('other_installation', $other['reason']);

        $result = PanelLicense::activate($key);
        $this->assertTrue($result['valid']);
        $this->assertSame('signed', $result['type']);
        $this->assertSame('Kunde GmbH', $result['label']);
        $this->assertTrue(PanelLicense::isValid());
        $this->assertSame($key, PanelLicense::storedKey());
    }

    public function testTamperedAndForeignSignaturesAreRejected(): void
    {
        $installation = PanelLicense::installationId();
        $key = $this->issue(['iid' => $installation]);
        [$prefix, $payload, $signature] = explode('.', $key);
        $forged = $prefix . '.' . rtrim(strtr(base64_encode(json_encode(['v' => 1, 'kid' => 'ffffffffffffffff', 'iid' => $installation])), '+/', '-_'), '=') . '.' . $signature;
        $this->assertSame('invalid', PanelLicense::inspect($forged, $installation)['reason']);

        $this->secretKey = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->assertSame('invalid', PanelLicense::inspect($this->issue(['iid' => $installation]), $installation)['reason']);
        $this->assertSame('invalid', PanelLicense::inspect('not-a-key', $installation)['reason']);
    }

    public function testExpiredAndRevokedKeysAreRejected(): void
    {
        $installation = PanelLicense::installationId();
        $expired = $this->issue(['iid' => $installation, 'exp' => time() - 60]);
        $this->assertSame('expired', PanelLicense::inspect($expired, $installation)['reason']);

        $key = $this->issue(['iid' => $installation, 'kid' => 'aaaaaaaaaaaaaaaa']);
        $this->assertTrue(PanelLicense::activate($key)['valid']);
        App::getInstance(true)->getConfig()->setSetting(ConfigInterface::PANEL_LICENSE_REVOKED, json_encode(['aaaaaaaaaaaaaaaa']));
        PanelLicense::resetCache();
        $this->assertFalse(PanelLicense::isValid());
        $this->assertSame('revoked', PanelLicense::status()['reason']);
    }

    public function testInvalidKeyKeepsTheStoredKey(): void
    {
        $key = $this->issue(['iid' => PanelLicense::installationId()]);
        PanelLicense::activate($key);
        $this->assertFalse(PanelLicense::activate('FP1.garbage.garbage')['valid']);
        $this->assertSame($key, PanelLicense::storedKey());
    }

    public function testKeyIssuedByThePcScriptIsAccepted(): void
    {
        // Issued by deploy/signing/fp-keys.py with the test seed 000102...1f.
        PanelLicense::overridePublicKeyForTests('03a107bff3ce10be1d70dd18e74bc09967e4d6309ba50d5f1ddc8664125531b8');
        $key = 'FP1.eyJ2IjoxLCJraWQiOiIxZGJlNjZjMmNlNTNiOTYyIiwiaWlkIjoiRlAtMTIzNC01Njc4LTlBQkMtREVGMCIsImlhdCI6MTc5NzQ5NzQxOSwibGJsIjoiVGVzdGt1bmRlIn0.fWqtFz32CFIR8_mkE0h26pFbr9ilhudCyL3PQZ3Ql-CH2nHNV652nUjGARmYxs8sEvUiyhlmFCv-OM3AvEraBw';
        $result = PanelLicense::inspect($key, 'FP-1234-5678-9ABC-DEF0');
        $this->assertTrue($result['valid']);
        $this->assertSame('1dbe66c2ce53b962', $result['key_id']);
        $this->assertSame('Testkunde', $result['label']);
        $this->assertNull($result['expires_at']);
    }

    public function testRevocationListFormats(): void
    {
        $this->assertSame(['aaaaaaaaaaaaaaaa', 'legacy'], PanelLicense::parseRevocationList('{"revoked":["AAAAAAAAAAAAAAAA",{"kid":"legacy"},"bad",3]}'));
        $this->assertSame([], PanelLicense::parseRevocationList('[]'));
        $this->assertNull(PanelLicense::parseRevocationList('{"other":1}'));
        $this->assertNull(PanelLicense::parseRevocationList(''));
        $this->assertIsArray(PanelLicense::parseRevocationList((string) file_get_contents(__DIR__ . '/../../app/Services/License/revoked.json')));
    }

    private function issue(array $claims): string
    {
        $payload = array_merge(['v' => 1, 'kid' => bin2hex(random_bytes(8)), 'iat' => time()], $claims);
        $encoded = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');
        $signature = sodium_crypto_sign_detached('FP1.' . $encoded, $this->secretKey);

        return 'FP1.' . $encoded . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }
}
