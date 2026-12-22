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

import { test, expect, ok } from './support/fixtures';

const REPO = 'https://github.com/juli22292/FeatherPanel';

test('the sidebar collapse label sits in the exact middle', async ({ page, signIn }) => {
    await signIn();
    await page.goto('/dashboard/open-source');

    const toggle = page.getByRole('button', { name: 'Toggle sidebar' }).filter({ hasText: 'Collapse' });
    const offset = () =>
        toggle.evaluate((button) => {
            const sidebar = button.closest('aside') ?? button.parentElement!;
            const node = button.textContent ? button.querySelector('span > span')! : button.querySelector('svg')!;
            const range = document.createRange();
            range.selectNodeContents(node);
            const inner = button.textContent ? range.getBoundingClientRect() : node.getBoundingClientRect();
            const outer = sidebar.getBoundingClientRect();
            return Math.abs(inner.left + inner.width / 2 - (outer.left + outer.width / 2));
        });
    await expect(toggle).toBeVisible();
    expect(await offset()).toBeLessThanOrEqual(1);
});

test('the open source page links to the repository of this panel', async ({ page, signIn }) => {
    await signIn();
    await page.goto('/dashboard/open-source');
    await expect(page.getByRole('link', { name: 'View source code' })).toHaveAttribute('href', REPO);
});

test('a VDS password can be copied without showing it', async ({ page, context, api, signIn }) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    await signIn();
    api.get(
        /^\/api\/user\/vm-instances\/7$/,
        ok({ instance: { id: 7, hostname: 'vm7', vm_type: 'qemu', is_owner: true } }),
    )
        .get(
            '/api/user/vm-instances/7/guest-access',
            ok({
                hostname: 'vm7',
                ip: '203.0.113.7',
                ssh_ports: [22],
                accounts: [{ username: 'root', kind: 'root', has_password: true }],
                can_manage_accounts: true,
                agent_available: true,
                preferred_username: 'e2e',
                setup_pending: false,
                additional_limit: 5,
            }),
        )
        .post('/api/user/vm-instances/7/guest-access', ok({ password: 'S3cret-e2e' }));
    await page.goto('/vds/7/guest-access');

    await page.getByRole('button', { name: 'Copy password' }).click();
    await expect.poll(() => page.evaluate(() => navigator.clipboard.readText())).toBe('S3cret-e2e');
    await expect(page.getByText('S3cret-e2e')).toHaveCount(0);
    expect(api.callsTo('POST', '/api/user/vm-instances/7/guest-access')[0].body).toEqual({
        action: 'reveal',
        username: 'root',
    });

    await page.getByRole('button', { name: 'Show password' }).click();
    await expect(page.getByText('S3cret-e2e')).toBeVisible();
});

test('a banned IP only sees the ban notice', async ({ page, api }) => {
    api.get('/api/user/session', {
        status: 403,
        body: {
            success: false,
            error: true,
            message: 'Your IP address is banned from this panel',
            error_message: 'Your IP address is banned from this panel',
            error_code: 'IP_BANNED',
            data: { reason: 'Abuse', expires_at: null },
        },
    });
    await page.goto('/auth/login');
    const gate = page.getByTestId('ip-ban-gate');
    await expect(gate).toContainText('Your IP address is banned');
    await expect(gate).toContainText('Abuse');
    await expect(gate).toContainText('Permanent');
});
