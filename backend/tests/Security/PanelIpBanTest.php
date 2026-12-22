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

namespace App\Tests\Security;

use App\App;
use App\Chat\Role;
use App\Chat\User;
use App\Chat\Database;
use App\Chat\BlockedIp;
use App\Chat\Permission;
use PHPUnit\Framework\TestCase;
use App\Helpers\PanelIpBlockGuard;
use Symfony\Component\HttpFoundation\Request;
use App\Controllers\Admin\BlockedIpsController;

/**
 * A banned IP is kept out of the whole panel, not only the registration form.
 */
class PanelIpBanTest extends TestCase
{
    private const IP = '198.51.100.23';

    private \PDO $pdo;
    private ?string $previousAddr;

    protected function setUp(): void
    {
        App::getInstance(false, true, true);
        $this->pdo = Database::getPdoConnection();
        $this->pdo->beginTransaction();
        $this->previousAddr = $_SERVER['REMOTE_ADDR'] ?? null;
        $_SERVER['REMOTE_ADDR'] = self::IP;
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        if ($this->previousAddr === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $this->previousAddr;
        }
    }

    public function testBannedIpIsRefusedOutsideRegistration(): void
    {
        $this->assertNull(PanelIpBlockGuard::check(Request::create('/api/user/auth/login', 'PUT')));
        BlockedIp::create('198.51.100.0/24', 'Abuse');

        foreach (['/api/user/auth/login', '/api/user/session', '/api/client/servers', '/api/wings/admin/node/1/system'] as $path) {
            $response = PanelIpBlockGuard::check(Request::create($path));
            $this->assertNotNull($response, $path);
            $this->assertSame(403, $response->getStatusCode());
            $body = json_decode((string) $response->getContent(), true);
            $this->assertSame('IP_BANNED', $body['error_code']);
            $this->assertSame('Abuse', $body['data']['reason']);
        }
    }

    public function testDaemonsAndPublicBootstrapStayReachable(): void
    {
        BlockedIp::create(self::IP);
        foreach (['/api/remote/servers', '/api/quilld-remote/config', '/api/health/ready', '/api/system/settings', '/api/selftest'] as $path) {
            $this->assertNull(PanelIpBlockGuard::check(Request::create($path)), $path);
        }
        $this->assertFalse(PanelIpBlockGuard::isExemptPath('/api/systematic'));
    }

    public function testExpiredBanAndOtherAddressesPass(): void
    {
        BlockedIp::create(self::IP, null, gmdate('Y-m-d H:i:s', time() - 60));
        BlockedIp::create('198.51.100.24');
        $this->assertNull(PanelIpBlockGuard::check(Request::create('/api/user/session')));
    }

    public function testOnlySessionsThatCanRemoveBansPass(): void
    {
        BlockedIp::create(self::IP);
        $this->assertNull(PanelIpBlockGuard::check($this->sessionRequest('admin.blocked_ips.delete')));
        $this->assertNotNull(PanelIpBlockGuard::check($this->sessionRequest('admin.users.view')));
    }

    public function testOwnAddressCannotBeBanned(): void
    {
        $request = Request::create('/api/admin/blocked-ips', 'PUT', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"ip":"198.51.100.0/24"}');
        $response = (new BlockedIpsController())->create($request);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('CANNOT_BAN_OWN_IP', json_decode((string) $response->getContent(), true)['error_code']);
        $this->assertNull(BlockedIp::findActiveMatch(self::IP));
    }

    private function sessionRequest(string $permission): Request
    {
        $suffix = bin2hex(random_bytes(4));
        $roleId = Role::createRole(['name' => 'ipban_' . $suffix, 'display_name' => 'IP ban test', 'color' => '#123456']);
        $this->assertIsInt($roleId);
        Permission::createPermission(['role_id' => $roleId, 'permission' => $permission]);
        $token = 'ipban-' . bin2hex(random_bytes(16));
        $id = User::createUser([
            'username' => 'ipban_' . $suffix,
            'first_name' => 'Ip',
            'last_name' => 'Ban',
            'email' => $suffix . '@example.test',
            'password' => 'unused',
            'uuid' => User::generateUuid(),
            'remember_token' => $token,
            'role_id' => $roleId,
        ]);
        $this->assertNotFalse($id);

        return Request::create('/api/admin/blocked-ips', 'GET', [], ['remember_token' => $token]);
    }
}
