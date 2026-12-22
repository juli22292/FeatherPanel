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

namespace Tests\Security;

use App\Helpers\SecurityStore;
use PHPUnit\Framework\TestCase;
use App\Helpers\TwoFactorResetGuard;

final class TwoFactorResetGuardTest extends TestCase
{
    private string $email;

    protected function setUp(): void
    {
        SecurityStore::$redisOverride = false;
        $this->email = 'guard-' . bin2hex(random_bytes(6)) . '@example.com';
    }

    protected function tearDown(): void
    {
        TwoFactorResetGuard::clear($this->email);
        SecurityStore::$redisOverride = null;
    }

    public function testBlocksAfterShortLimitAndIgnoresCase(): void
    {
        for ($i = 0; $i < TwoFactorResetGuard::SHORT_ATTEMPTS; ++$i) {
            $this->assertSame(0, TwoFactorResetGuard::reserve($i % 2 ? strtoupper($this->email) : $this->email));
        }
        $wait = TwoFactorResetGuard::reserve(' ' . strtoupper($this->email));
        $this->assertGreaterThan(0, $wait);
        $this->assertLessThanOrEqual(TwoFactorResetGuard::SHORT_WINDOW_SECONDS, $wait);
    }

    public function testDailyLimitHoldsAcrossShortWindows(): void
    {
        $allowed = 0;
        for ($i = 0; $i < 30; ++$i) {
            // A new short window begins every time.
            SecurityStore::delete('2fa_reset:short:' . hash('sha256', $this->email));
            $allowed += TwoFactorResetGuard::reserve($this->email) === 0 ? 1 : 0;
        }
        $this->assertSame(TwoFactorResetGuard::DAILY_ATTEMPTS, $allowed);
        $this->assertGreaterThan(TwoFactorResetGuard::SHORT_WINDOW_SECONDS, TwoFactorResetGuard::reserve($this->email));
    }

    public function testClearResetsBothLimits(): void
    {
        for ($i = 0; $i < 8; ++$i) {
            TwoFactorResetGuard::reserve($this->email);
        }
        TwoFactorResetGuard::clear($this->email);
        $this->assertSame(0, TwoFactorResetGuard::reserve($this->email));
    }

    public function testEligibility(): void
    {
        $user = ['two_fa_enabled' => 'true', 'two_fa_key' => 'JBSWY3DPEHPK3PXP', 'banned' => 'false', 'deleted' => 'false'];
        $this->assertTrue(TwoFactorResetGuard::isEligible($user));
        $this->assertFalse(TwoFactorResetGuard::isEligible(null));
        foreach (['two_fa_enabled' => 'false', 'two_fa_key' => '', 'banned' => 'true', 'deleted' => 'true'] as $key => $value) {
            $this->assertFalse(TwoFactorResetGuard::isEligible([$key => $value] + $user), $key);
        }
    }

    public function testAccountsWithAdminPermissionsAreRecognized(): void
    {
        $this->assertTrue(TwoFactorResetGuard::isAdmin(['admin.root']));
        $this->assertTrue(TwoFactorResetGuard::isAdmin(['user.api_keys.create', 'admin.tickets.view']));
        $this->assertFalse(TwoFactorResetGuard::isAdmin(['user.api_keys.create']));
        $this->assertFalse(TwoFactorResetGuard::isAdmin([]));
    }
}
