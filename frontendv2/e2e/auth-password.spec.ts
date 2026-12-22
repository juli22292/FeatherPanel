/*
This file is part of FeatherPanel.

Copyright (C) 2025 MythicalSystems Studios
Copyright (C) 2025 FeatherPanel Contributors
Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)

This program is free software: you can redistribute it and/or modify
it under the terms of the GNU Affero General Public License as published
by the Free Software Foundation, either version 3 of the License, or
(at your option) any later version.

See the LICENSE file or <https://www.gnu.org/licenses/>.
*/

import { test, expect } from './support/fixtures';
import { ok, fail } from './support/mock-api';
import { ANALYTICS_CONSENT_COOKIE_NAME } from '../src/lib/analytics-cookie';

// The cookie prompt is a fixed banner that would cover the links below the form.
test.beforeEach(async ({ context, baseURL }) => {
    await context.addCookies([{ name: ANALYTICS_CONSENT_COOKIE_NAME, value: 'denied', url: baseURL! }]);
});

test.describe('sign-up password generator', () => {
    test('fills in a new password that meets every rule on each click', async ({ page, api }) => {
        api.get(
            '/api/system/settings',
            ok({ settings: { registration_enabled: 'true', password_min_length: '32' }, core: { license_valid: true } }),
        );
        await page.goto('/auth/register');
        const password = page.getByPlaceholder('Create a strong password');
        await expect(password).toHaveAttribute('type', 'password');

        const seen = new Set<string>();
        for (let i = 0; i < 25; i++) {
            await page.getByRole('button', { name: 'Generate a strong password' }).click();
            const value = await password.inputValue();
            expect(value).toHaveLength(32);
            for (const rule of [/[A-Z]/, /[a-z]/, /\d/, /[^A-Za-z\d]/]) expect(value).toMatch(rule);
            seen.add(value);
        }
        expect(seen.size).toBe(25);
        await expect(password).toHaveAttribute('type', 'text');
        await page.getByRole('button', { name: 'Hide password' }).click();
        await expect(password).toHaveAttribute('type', 'password');
    });
});

test.describe('password reset with a two-factor code', () => {
    test.beforeEach(async ({ page, api }) => {
        api.get('/api/system/settings', ok({ settings: {}, core: { license_valid: true } }));
        await page.goto('/auth/forgot-password');
    });

    test('asks for a valid email first', async ({ page }) => {
        await page.getByRole('button', { name: 'Use two-factor code instead' }).click();
        await expect(page.getByRole('alert').filter({ hasText: /fill/i })).toBeVisible();
        await expect(page.getByPlaceholder('000000')).toHaveCount(0);
    });

    test('a correct code leads to choosing a new password', async ({ page, api }) => {
        api.post('/api/user/auth/forgot-password/two-factor', ok({ token: 'reset-token', expires_in: 600 }));
        api.get('/api/user/auth/reset-password', ok(null));
        await page.getByPlaceholder('john@example.com').fill('jane@example.com');
        await page.getByRole('button', { name: 'Use two-factor code instead' }).click();
        await expect(page.getByText('jane@example.com')).toBeVisible();
        await page.getByPlaceholder('000000').fill('123456');
        await page.getByRole('button', { name: 'Continue' }).click();
        await expect(page).toHaveURL(/\/auth\/reset-password\?token=reset-token/);
        await expect(page.getByRole('heading', { name: 'Set new password' })).toBeVisible();
    });

    test('a rejected code shows the error, and email stays available', async ({ page, api }) => {
        api.post('/api/user/auth/forgot-password/two-factor', fail(400, 'TWO_FACTOR_RESET_FAILED', 'nope'));
        await page.getByPlaceholder('john@example.com').fill('jane@example.com');
        await page.getByRole('button', { name: 'Use two-factor code instead' }).click();
        await page.getByPlaceholder('000000').fill('123456');
        await page.getByRole('button', { name: 'Continue' }).click();
        await expect(page.getByRole('alert').filter({ hasText: 'could not be accepted' })).toBeVisible();
        await expect(page.getByPlaceholder('000000')).toHaveValue('');
        await page.getByRole('button', { name: 'Use email instead' }).click();
        await expect(page.getByPlaceholder('john@example.com')).toHaveValue('jane@example.com');
    });
});
