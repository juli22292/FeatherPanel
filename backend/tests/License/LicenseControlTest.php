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
use App\Chat\Database;
use App\Config\ConfigInterface;
use PHPUnit\Framework\TestCase;
use App\Services\License\PanelLicense;
use App\Services\License\LicenseIssuer;
use App\Services\License\LicensePanels;
use App\Services\License\LicenseReport;
use App\Services\License\LicenseActivation;
use Symfony\Component\HttpFoundation\Request;
use App\Controllers\System\LicenseControlController;

/**
 * Reports of customer panels, the signed answer and the access of the Admin Control Center.
 * The test database plays both sides: issuer and customer panel.
 */
class LicenseControlTest extends TestCase
{
    private const OTHER = 'FP-1234-5678-9ABC-DEF0';
    private const IP = '203.0.113.7';
    private const SETTINGS = [
        ConfigInterface::PANEL_LICENSE_KEY,
        ConfigInterface::PANEL_LICENSE_SIGNING_KEY,
        ConfigInterface::PANEL_LICENSE_ISSUED,
        ConfigInterface::PANEL_LICENSE_GITHUB_TOKEN,
        ConfigInterface::PANEL_LICENSE_REVOKED,
        ConfigInterface::PANEL_LICENSE_CONTROL_TOKEN,
        ConfigInterface::PANEL_LICENSE_REPORT_URL,
        ConfigInterface::PANEL_LICENSE_CONTROL,
    ];

    private string $installation;

    /** @var array<string, ?string> */
    private array $previous = [];

    protected function setUp(): void
    {
        if (!defined('APP_VERSION')) {
            define('APP_VERSION', 'v1.6.2.2');
        }
        App::getInstance(false, true, true);
        $config = App::getInstance(true)->getConfig();
        foreach (self::SETTINGS as $name) {
            $this->previous[$name] = $config->getSetting($name, null);
            $config->setSetting($name, null);
        }
        $this->clearTables();
        $seed = random_bytes(32);
        PanelLicense::overridePublicKeyForTests(bin2hex(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed))));
        LicenseIssuer::setSigningKey(bin2hex($seed));
        $config->setSetting(ConfigInterface::PANEL_LICENSE_REPORT_URL, 'https://panel.example.org');
        $this->installation = PanelLicense::installationId();
        $_SERVER['REMOTE_ADDR'] = self::IP;
    }

    protected function tearDown(): void
    {
        $this->clearTables();
        $config = App::getInstance(true)->getConfig();
        foreach ($this->previous as $name => $value) {
            $config->setSetting($name, $value);
        }
        PanelLicense::overridePublicKeyForTests(null);
    }

    public function testReportListsThePanelAndTheAnswerIsAccepted(): void
    {
        $issued = LicenseIssuer::issue($this->installation, 'Kunde GmbH', 30);
        $this->assertTrue(LicenseActivation::activate($issued['key'])['valid']);

        $report = LicenseReport::prepare('running');
        $this->assertSame('https://panel.example.org/api/system/license-report', $report['url']);
        $this->exchange($report['body']);

        $panels = LicensePanels::all();
        $this->assertCount(1, $panels);
        $this->assertSame($this->installation, $panels[0]['installation_id']);
        $this->assertSame('Kunde GmbH', $panels[0]['label']);
        $this->assertSame(APP_VERSION, $panels[0]['version']);
        $this->assertSame(self::IP, $panels[0]['ips'][0]['ip']);
        $this->assertNull(LicenseReport::notice());
    }

    public function testAnswersForAnotherPanelOrReportAreRefused(): void
    {
        LicenseActivation::activate(LicenseIssuer::issue($this->installation, null, null)['key']);
        $body = LicenseReport::prepare('running')['body'];
        $answer = LicensePanels::receive($body, self::IP);
        $this->assertIsString($answer);

        $this->assertFalse(LicenseReport::accept($answer, $this->installation, bin2hex(random_bytes(16))));
        $this->assertFalse(LicenseReport::accept($answer, self::OTHER, $body['nonce']));
        $this->assertFalse(LicenseReport::accept(substr($answer, 0, -4) . 'AAAA', $this->installation, $body['nonce']));
        $this->assertTrue(LicenseReport::accept($answer, $this->installation, $body['nonce']));
        // A signed answer is not an activation key.
        $this->assertFalse(PanelLicense::inspect($answer, $this->installation)['valid']);
    }

    public function testInvalidReportsAreRefused(): void
    {
        $key = LicenseIssuer::redeem(LicenseIssuer::issue($this->installation, null, null)['key'], $this->installation)['license'];
        $valid = ['installation_id' => $this->installation, 'key' => $key, 'version' => 'v1.6.2.2', 'state' => 'running', 'notice_seen' => null, 'nonce' => str_repeat('a', 32)];
        foreach ([
            ['installation_id' => 'x'], ['installation_id' => self::OTHER], ['key' => 'FP1.x.y'], ['version' => '<b>'],
            ['state' => 'other'], ['nonce' => 'short'], ['nonce' => null], ['version' => ['v1']],
        ] as $change) {
            $this->assertNull(LicensePanels::receive($change + $valid, self::IP), (string) json_encode($change));
        }
        $this->assertNull(LicensePanels::receive($valid, 'unknown'));
        $this->assertSame([], LicensePanels::all());
        $this->assertNotNull(LicensePanels::receive($valid, self::IP));
        // Without a key nobody can speak for a panel that already proved who it is.
        $this->assertNull(LicensePanels::receive(['key' => null] + $valid, self::IP));
    }

    public function testRenewedKeyAndRevocationReachThePanel(): void
    {
        $first = LicenseIssuer::issue($this->installation, 'Kunde', 5);
        LicenseActivation::activate($first['key']);
        $second = LicenseIssuer::issue($this->installation, 'Kunde', 400);
        $this->exchange(LicenseReport::prepare('running')['body']);
        $this->assertSame($second['entry']['kid'], PanelLicense::status()['key_id']);

        LicenseIssuer::revoke($second['entry']['kid']);
        App::getInstance(true)->getConfig()->setSetting(ConfigInterface::PANEL_LICENSE_REVOKED, null);
        PanelLicense::resetCache();
        $this->assertTrue(PanelLicense::isValid());
        // The issuer knows the revocation from its own list; the panel learns it from the answer.
        App::getInstance(true)->getConfig()->setSetting(ConfigInterface::PANEL_LICENSE_REVOKED, (string) json_encode(['revoked' => [$second['entry']['kid']]]));
        $body = LicenseReport::prepare('running')['body'];
        $answer = LicensePanels::receive($body, self::IP);
        App::getInstance(true)->getConfig()->setSetting(ConfigInterface::PANEL_LICENSE_REVOKED, null);
        $this->assertTrue(LicenseReport::accept($answer, $this->installation, $body['nonce']));
        $this->assertSame('revoked', PanelLicense::status()['reason']);
    }

    public function testNoticeIsShownConfirmedAndWithdrawn(): void
    {
        LicenseActivation::activate(LicenseIssuer::issue($this->installation, 'Kunde', null)['key']);
        $this->assertFalse(LicensePanels::sendNotice($this->installation, 'Zu frueh'));
        $this->exchange(LicenseReport::prepare('running')['body']);
        $this->assertTrue(LicensePanels::sendNotice($this->installation, 'Bitte umstellen'));
        $this->exchange(LicenseReport::prepare('running')['body']);
        $this->assertSame('Bitte umstellen', LicenseReport::notice()['reason']);
        $this->assertNull(LicensePanels::all()[0]['notice']['seen_at']);

        $this->exchange(LicenseReport::prepare('running')['body']);
        $this->assertNotNull(LicensePanels::all()[0]['notice']['seen_at']);

        $this->assertTrue(LicensePanels::withdrawNotice($this->installation));
        $this->exchange(LicenseReport::prepare('running')['body']);
        $this->assertNull(LicenseReport::notice());

        LicensePanels::sendNotice($this->installation, 'Noch einmal');
        $this->exchange(LicenseReport::prepare('official')['body']);
        $this->assertSame('official', LicensePanels::all()[0]['state']);
        $this->assertNull(LicensePanels::all()[0]['notice']);
        $this->assertFalse(LicensePanels::sendNotice($this->installation, 'Schon umgestellt'));
    }

    public function testNothingIsSentWithoutAddressOrKey(): void
    {
        $this->assertNull(LicenseReport::prepare('running'));
        LicenseActivation::activate(LicenseIssuer::issue($this->installation, null, null)['key']);
        $this->assertNotNull(LicenseReport::prepare('running'));
        App::getInstance(true)->getConfig()->setSetting(ConfigInterface::PANEL_LICENSE_REPORT_URL, null);
        $this->assertNull(LicenseReport::prepare('running'));
    }

    public function testReportAddressMustBeHttps(): void
    {
        $this->assertSame('https://panel.example.org', PanelLicense::parseReportUrl('{"report_url":"https://panel.example.org"}'));
        foreach (['http://panel.example.org', 'https://panel.example.org/path', 'https://user@panel.example.org', 'file:///etc/passwd', ''] as $url) {
            $this->assertNull(PanelLicense::parseReportUrl((string) json_encode(['report_url' => $url])), $url);
        }
        $this->assertNull(PanelLicense::parseReportUrl('{"revoked":[]}'));
        $this->assertNotNull(PanelLicense::parseReportUrl((string) file_get_contents(__DIR__ . '/../../app/Services/License/revoked.json')));
    }

    public function testControlCenterNeedsItsToken(): void
    {
        $controller = new LicenseControlController();
        $this->assertSame(401, $controller->state($this->request('fpc_' . str_repeat('0', 64)))->getStatusCode());
        $token = LicenseIssuer::createControlToken();
        $this->assertSame(200, $controller->state($this->request($token))->getStatusCode());
        $this->assertStringNotContainsString($token, (string) App::getInstance(true)->getConfig()->getSetting(ConfigInterface::PANEL_LICENSE_CONTROL_TOKEN, ''));

        $replaced = LicenseIssuer::createControlToken();
        $this->assertSame(401, $controller->state($this->request($token))->getStatusCode());
        LicenseIssuer::removeControlToken();
        $this->assertSame(401, $controller->state($this->request($replaced))->getStatusCode());
        $this->assertSame(401, $controller->revoke($this->request($replaced), 'x')->getStatusCode());

        LicenseIssuer::removeSigningKey();
        $this->assertSame(404, $controller->state($this->request($replaced))->getStatusCode());
        $this->assertSame(404, $controller->report($this->request(null, []))->getStatusCode());
    }

    public function testControlCenterManagesKeys(): void
    {
        $controller = new LicenseControlController();
        $token = LicenseIssuer::createControlToken();
        $end = time() + 90 * 86400;
        $answer = $controller->issue($this->request($token, ['installation_id' => self::OTHER, 'label' => 'Kunde', 'note' => 'Notiz', 'expires_at' => $end]));
        $this->assertSame(201, $answer->getStatusCode());
        $this->assertSame(400, $controller->issue($this->request($token, ['installation_id' => self::OTHER, 'expires_at' => time() - 1]))->getStatusCode());
        $this->assertSame(400, $controller->issue($this->request($token, ['installation_id' => 'x']))->getStatusCode());

        $entry = $this->data($controller->state($this->request($token)))['issued'][0];
        $this->assertSame(['Kunde', 'Notiz', $end], [$entry['label'], $entry['note'], $entry['expires_at']]);
        $this->assertTrue(PanelLicense::inspect($entry['key'], self::OTHER)['valid']);

        $this->assertSame(200, $controller->describe($this->request($token, ['label' => 'Neuer Name', 'note' => '']), $entry['kid'])->getStatusCode());
        $this->assertSame(404, $controller->describe($this->request($token, ['label' => 'x']), 'ffffffffffffffff')->getStatusCode());
        $this->assertSame(200, $controller->revoke($this->request($token), $entry['kid'])->getStatusCode());
        $entry = $this->data($controller->state($this->request($token)))['issued'][0];
        $this->assertSame(['Neuer Name', ''], [$entry['label'], $entry['note']]);
        $this->assertNotNull($entry['revoked_at']);
    }

    public function testShortKeyIsExchangedForTheSignedLicense(): void
    {
        $controller = new LicenseControlController();
        $issued = LicenseIssuer::issue($this->installation, 'Kunde', 30);
        $this->assertMatchesRegularExpression('/^sp_a_[0-9A-Za-z]{27}$/D', $issued['key']);
        $nonce = bin2hex(random_bytes(16));
        $body = ['installation_id' => $this->installation, 'key' => $issued['key'], 'nonce' => $nonce];
        $answer = $this->data($controller->activate($this->request(null, $body)))['answer'];

        // Only the answer to exactly this request counts, and only with the provider's signature.
        $this->assertSame('unreachable', LicenseActivation::accept($answer, $this->installation, bin2hex(random_bytes(16)))['reason']);
        $this->assertSame('unreachable', LicenseActivation::accept($answer, self::OTHER, $nonce)['reason']);
        $this->assertSame('unreachable', LicenseActivation::accept(substr($answer, 0, -4) . 'AAAA', $this->installation, $nonce)['reason']);
        $this->assertSame('', PanelLicense::storedKey());
        $this->assertTrue(LicenseActivation::accept($answer, $this->installation, $nonce)['valid']);
        $status = PanelLicense::status();
        $this->assertSame([$issued['entry']['kid'], 'Kunde', $issued['entry']['expires_at']], [$status['key_id'], $status['label'], $status['expires_at']]);

        $code = fn (array $change): string => json_decode((string) $controller->activate($this->request(null, $change + $body))->getContent(), true)['error_code'];
        $this->assertSame('LICENSE_KEY_OTHER_INSTALLATION', $code(['installation_id' => self::OTHER]));
        $this->assertSame('LICENSE_KEY_INVALID', $code(['key' => 'sp_a_' . str_repeat('A', 27)]));
        $this->assertSame('LICENSE_KEY_INVALID', $code(['nonce' => 'x']));
        LicenseIssuer::revoke($issued['entry']['kid']);
        $this->assertSame('LICENSE_KEY_REVOKED', $code([]));
        LicenseIssuer::removeSigningKey();
        $this->assertSame(404, $controller->activate($this->request(null, $body))->getStatusCode());
    }

    public function testAPanelCannotActivateItselfWithoutTheProvider(): void
    {
        $issued = LicenseIssuer::issue($this->installation, null, null);
        $long = LicenseIssuer::redeem($issued['key'], $this->installation)['license'];
        LicenseIssuer::removeSigningKey();
        App::getInstance(true)->getConfig()->setSetting(ConfigInterface::PANEL_LICENSE_REPORT_URL, 'https://127.0.0.1:1');
        foreach ([$issued['key'], $long] as $key) {
            $this->assertSame(['valid' => false, 'reason' => 'unreachable'], LicenseActivation::activate($key));
        }
        $this->assertSame('invalid', LicenseActivation::activate('some password')['reason']);
        $this->assertSame('', PanelLicense::storedKey());

        App::getInstance(true)->getConfig()->setSetting(ConfigInterface::PANEL_LICENSE_REPORT_URL, null);
        $this->assertSame('https://server-panel.carrot.gay', PanelLicense::providerUrl());
    }

    public function testDeletedKeyDisappearsButStaysRevoked(): void
    {
        $controller = new LicenseControlController();
        $token = LicenseIssuer::createControlToken();
        $issued = LicenseIssuer::issue($this->installation, 'Kunde', null);
        $kid = $issued['entry']['kid'];
        LicenseActivation::activate($issued['key']);
        $body = LicenseReport::prepare('running')['body'];
        $this->exchange($body);

        $this->assertSame(401, $controller->delete($this->request(null), $kid)->getStatusCode());
        $this->assertSame(404, $controller->delete($this->request($token), 'ffffffffffffffff')->getStatusCode());
        $this->assertSame(409, $controller->delete($this->request($token), $kid)->getStatusCode());
        LicenseIssuer::revoke($kid);
        $this->assertSame(200, $controller->delete($this->request($token), $kid)->getStatusCode());

        $state = $this->data($controller->state($this->request($token)));
        $this->assertSame([[], []], [$state['issued'], $state['panels']]);
        $this->assertSame([], LicenseIssuer::status()['issued']);
        $this->assertStringNotContainsString('Kunde', (string) json_encode(LicenseIssuer::issued()));

        // The hourly download replaces the public list; without a GitHub token it does not contain the key.
        App::getInstance(true)->getConfig()->setSetting(ConfigInterface::PANEL_LICENSE_REVOKED, null);
        PanelLicense::resetCache();
        $this->assertSame('revoked', LicenseIssuer::redeem($issued['key'], $this->installation)['reason']);
        $this->exchange($body);
        $this->assertSame('revoked', PanelLicense::status()['reason']);
        $this->assertSame([], LicensePanels::all());

        // A new license for the same installation works and is listed again.
        $new = LicenseIssuer::issue($this->installation, 'Kunde', null);
        $this->exchange($body);
        $this->assertTrue(PanelLicense::isValid());
        $this->exchange(LicenseReport::prepare('running')['body']);
        $this->assertSame($new['entry']['kid'], LicensePanels::all()[0]['kid']);
    }

    /** @param array<string, mixed> $body */
    private function exchange(array $body): void
    {
        $answer = $this->data((new LicenseControlController())->report($this->request(null, $body)))['answer'];
        $this->assertTrue(LicenseReport::accept($answer, $body['installation_id'], $body['nonce']));
    }

    /** @param array<string, mixed>|null $body */
    private function request(?string $token, ?array $body = null): Request
    {
        $request = Request::create('/', $body === null ? 'GET' : 'POST', content: $body === null ? '' : (string) json_encode($body));
        if ($token !== null) {
            $request->headers->set('Authorization', 'Bearer ' . $token);
        }

        return $request;
    }

    /** @return array<string, mixed> */
    private function data(Symfony\Component\HttpFoundation\Response $response): array
    {
        return json_decode((string) $response->getContent(), true)['data'];
    }

    private function clearTables(): void
    {
        foreach (['featherpanel_license_panels', 'featherpanel_license_keys'] as $table) {
            Database::getPdoConnection()->exec("DELETE FROM {$table}");
        }
    }
}
