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
use App\Services\License\LicenseIssuer;

class LicenseIssuerTest extends TestCase
{
    private const SETTINGS = [
        ConfigInterface::PANEL_LICENSE_SIGNING_KEY,
        ConfigInterface::PANEL_LICENSE_ISSUED,
        ConfigInterface::PANEL_LICENSE_GITHUB_TOKEN,
        ConfigInterface::PANEL_LICENSE_REVOKED,
        ConfigInterface::PANEL_LICENSE_CONTROL,
    ];

    private string $seed;

    /** @var array<string, ?string> */
    private array $previous = [];

    protected function setUp(): void
    {
        App::getInstance(false, true, true);
        $config = App::getInstance(true)->getConfig();
        foreach (self::SETTINGS as $name) {
            $this->previous[$name] = $config->getSetting($name, null);
            $config->setSetting($name, null);
        }
        $this->seed = random_bytes(32);
        PanelLicense::overridePublicKeyForTests(bin2hex(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($this->seed))));
    }

    protected function tearDown(): void
    {
        $config = App::getInstance(true)->getConfig();
        foreach ($this->previous as $name => $value) {
            $config->setSetting($name, $value);
        }
        PanelLicense::overridePublicKeyForTests(null);
    }

    public function testOnlyTheMatchingPrivateKeyEnablesIssuing(): void
    {
        $this->assertFalse(LicenseIssuer::isEnabled());
        $this->assertFalse(LicenseIssuer::setSigningKey(bin2hex(random_bytes(32))));
        $this->assertFalse(LicenseIssuer::setSigningKey('not hex'));
        $this->assertFalse(LicenseIssuer::isEnabled());
        $this->assertNull(LicenseIssuer::issue('FP-1234-5678-9ABC-DEF0', null, null));

        $this->assertTrue(LicenseIssuer::setSigningKey(strtoupper(bin2hex($this->seed)) . "\n"));
        $this->assertTrue(LicenseIssuer::isEnabled());

        LicenseIssuer::removeSigningKey();
        $this->assertFalse(LicenseIssuer::isEnabled());
    }

    public function testIssuedKeysActivateTheirInstallationAndAreListed(): void
    {
        LicenseIssuer::setSigningKey(bin2hex($this->seed));
        $result = LicenseIssuer::issue('fp-1234-5678-9abc-def0', 'Kunde GmbH', 30);
        $this->assertNotNull($result);

        $check = PanelLicense::inspect((string) LicenseIssuer::redeem($result['key'], 'FP-1234-5678-9ABC-DEF0')['license'], 'FP-1234-5678-9ABC-DEF0');
        $this->assertTrue($check['valid']);
        $this->assertSame('Kunde GmbH', $check['label']);
        $this->assertSame($result['entry']['kid'], $check['key_id']);
        $this->assertEqualsWithDelta(time() + 30 * 86400, $check['expires_at'], 5);
        $this->assertSame('other_installation', LicenseIssuer::redeem($result['key'], 'FP-0000-0000-0000-0000')['reason']);

        $status = LicenseIssuer::status();
        $this->assertCount(1, $status['issued']);
        $this->assertSame('FP-1234-5678-9ABC-DEF0', $status['issued'][0]['installation_id']);
        $this->assertStringNotContainsString($result['key'], json_encode($status));
        $this->assertNull(LicenseIssuer::issue('invalid', null, null));
    }

    public function testRevokingWithoutGithubTokenRevokesLocally(): void
    {
        LicenseIssuer::setSigningKey(bin2hex($this->seed));
        $result = LicenseIssuer::issue('FP-1234-5678-9ABC-DEF0', null, null);
        $kid = $result['entry']['kid'];

        $this->assertFalse(LicenseIssuer::revoke('ffffffffffffffff')['found']);
        $revoked = LicenseIssuer::revoke($kid);
        $this->assertTrue($revoked['found']);
        $this->assertFalse($revoked['published']);
        $this->assertNotNull(LicenseIssuer::issued()[0]['revoked_at']);
        $this->assertContains($kid, PanelLicense::revokedKeyIds());
        $this->assertSame('revoked', LicenseIssuer::redeem($result['key'], 'FP-1234-5678-9ABC-DEF0')['reason']);
    }

    public function testGithubTokenValidation(): void
    {
        $this->assertFalse(LicenseIssuer::setGithubToken('bad token!'));
        $this->assertTrue(LicenseIssuer::setGithubToken('github_pat_' . str_repeat('A1', 20)));
        $this->assertTrue(LicenseIssuer::status()['github_configured']);
        $this->assertTrue(LicenseIssuer::setGithubToken(''));
        $this->assertFalse(LicenseIssuer::status()['github_configured']);
    }
}
