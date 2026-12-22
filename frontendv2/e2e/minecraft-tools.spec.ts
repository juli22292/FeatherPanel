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

import { expect, ok, SERVER_SHORT, server, test } from './support/fixtures';
import type { MockApi } from './support/mock-api';

const SERVER_API = `/api/user/servers/${SERVER_SHORT}`;

const adminSettings = {
    settings: {
        plugins: { enabled: true, spell_mode: 'auto', spell_ids: [], providers: ['modrinth', 'hangar'] },
        datapacks: { enabled: true, spell_mode: 'auto', spell_ids: [] },
    },
    spells: [
        { id: 1, name: 'Paper', minecraft: true },
        { id: 2, name: 'Rust', minecraft: false },
    ],
    providers: ['modrinth', 'hangar', 'spigotmc', 'polymart', 'curseforge'],
    curseforge_key_set: false,
    legacy_addons: ['minecraftpluginmanger'],
};

function mockServer(api: MockApi, tools: { plugins: boolean; datapacks: boolean }) {
    const data = { ...server, minecraft_tools: tools };
    api.get(SERVER_API, ok(data)).get('/api/user/servers', ok({ servers: [data] }));
    api.get(
        `${SERVER_API}/minecraft-plugins/options`,
        ok({ providers: ['modrinth', 'hangar'], minecraft_versions: ['1.21.8', '1.21.4'] }),
    )
        .get(
            `${SERVER_API}/minecraft-plugins/search`,
            ok({
                plugins: [
                    {
                        id: 'luckperms',
                        name: 'LuckPerms',
                        short_description: 'A permissions plugin',
                        url: 'https://modrinth.com/plugin/luckperms',
                        icon_url: null,
                        external_url: null,
                    },
                    {
                        id: 'paid',
                        name: 'Paid plugin',
                        short_description: 'Only sold on its own site',
                        url: 'https://example.com/paid',
                        icon_url: null,
                        external_url: 'https://example.com/paid',
                    },
                ],
                pagination: { current_page: 1, per_page: 12, total: 30, total_pages: 3 },
            }),
        )
        .get(
            `${SERVER_API}/minecraft-plugins/versions`,
            ok({ versions: [{ id: 'v5', name: '5.5.0', game_versions: ['1.21.8'] }] }),
        )
        .post(`${SERVER_API}/minecraft-plugins/install`, ok({ file: 'LuckPerms-5.5.0.jar' }))
        .get(
            `${SERVER_API}/minecraft-plugins/installed`,
            ok({
                plugins: [
                    {
                        id: 7,
                        provider: 'modrinth',
                        file: 'LuckPerms-5.4.0.jar',
                        name: 'LuckPerms',
                        status: 'managed',
                        version_name: '5.4.0',
                        url: null,
                        update: { version_id: 'v5', version_name: '5.5.0' },
                        checked: true,
                    },
                    {
                        id: null,
                        provider: null,
                        file: 'NetworkCore.jar',
                        name: null,
                        status: null,
                        version_name: null,
                        url: null,
                        update: null,
                        checked: false,
                    },
                ],
            }),
        )
        .post(
            `${SERVER_API}/minecraft-plugins/installed/check`,
            ok({
                plugin: {
                    id: null,
                    provider: null,
                    file: 'NetworkCore.jar',
                    name: 'Network Core',
                    status: 'closed',
                    version_name: '1.0',
                    url: null,
                    update: null,
                    checked: true,
                },
            }),
        )
        .post(`${SERVER_API}/minecraft-plugins/installed/7/update`, ok({ file: 'LuckPerms-5.5.0.jar' }));
    api.get(
        `${SERVER_API}/minecraft-datapacks/options`,
        ok({ worlds: [{ name: 'world' }], versions: ['1.21', '1.20'], version: '1.21', detected: '1.21' }),
    )
        .get(
            `${SERVER_API}/minecraft-datapacks/packs`,
            ok({
                categories: [
                    {
                        category: 'Survival',
                        packs: [
                            { name: 'graves', display: 'Graves', description: 'Keeps <b>items</b>', version: '3.0.0' },
                            { name: 'afk display', display: 'AFK Display', description: 'Shows AFK', version: '1.1.0' },
                        ],
                    },
                ],
            }),
        )
        .post(
            `${SERVER_API}/minecraft-datapacks/install`,
            ok({ directory: '/world/datapacks', files: ['graves.zip'] }),
        );
}

test('admin finds the built-in tools in their own section and saves the settings', async ({ page, api, signIn }) => {
    await signIn();
    api.get('/api/admin/minecraft-tools', ok(adminSettings)).put(
        '/api/admin/minecraft-tools/plugins',
        ok({ settings: adminSettings.settings, curseforge_key_set: true }),
    );
    await page.goto('/admin/minecraft-plugin-manager');

    await expect(page.getByRole('button', { name: 'ServerPanel System', exact: true })).toBeVisible();
    await expect(page.locator('a[href="/admin/minecraft-datapacks"]').first()).toBeVisible();
    for (const path of ['subdomains', 'changelog-settings', 'license']) {
        await expect(page.locator(`a[href="/admin/${path}"]`).first()).toBeVisible();
    }

    await page.getByRole('checkbox', { name: 'SpigotMC' }).click();
    await page.locator('input[type="password"]').fill('test-key');
    await page.getByRole('button', { name: 'Save changes' }).click();
    await expect.poll(() => api.callsTo('PUT', '/api/admin/minecraft-tools/plugins').length).toBe(1);
    expect(api.callsTo('PUT', '/api/admin/minecraft-tools/plugins')[0].body).toEqual({
        enabled: true,
        spell_mode: 'auto',
        spell_ids: [],
        providers: ['modrinth', 'hangar', 'spigotmc'],
        curseforge_api_key: 'test-key',
    });
});

test('subdomains stay in the settings and are repeated in the ServerPanel section', async ({ page, signIn }) => {
    await signIn();
    await page.goto('/admin/section/settings');
    // The tab and the card of the settings section, and the row in the sidebar.
    await expect(page.locator('a[href="/admin/subdomains"]')).toHaveCount(3);
});

test('an installed addon is shown next to the built-in tool', async ({ page, api, signIn }) => {
    await signIn();
    mockServer(api, { plugins: true, datapacks: true });
    api.get(
        '/api/system/plugin-sidebar',
        ok({
            sidebar: {
                server: {
                    '/minecraftpluginmanger': {
                        name: 'Addon Plugin Manager',
                        icon: '🔍',
                        category: 'server',
                        group: 'Minecraft Java Edition',
                        plugin: 'minecraftpluginmanger',
                        redirect: '/minecraftpluginmanger',
                    },
                },
                client: {},
                admin: {},
                vds: {},
                webspace: {},
            },
        }),
    );
    await page.goto(`/server/${SERVER_SHORT}/minecraft-plugins`);
    await expect(page.locator(`a[href="/server/${SERVER_SHORT}/minecraft-plugins"]`).first()).toBeVisible();
    await expect(page.getByText('Addon Plugin Manager').first()).toBeVisible();
});

test('installs and updates a plugin on the server', async ({ page, api, signIn }) => {
    await signIn();
    mockServer(api, { plugins: true, datapacks: true });
    await page.goto(`/server/${SERVER_SHORT}/minecraft-plugins`);

    await expect(page.getByRole('button', { name: 'More tools', exact: true })).toBeVisible();
    // The paid plugin only links to its site.
    await expect(page.getByRole('button', { name: 'Install', exact: true })).toHaveCount(1);
    await page.getByRole('button', { name: 'Install', exact: true }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByRole('combobox')).toHaveValue('v5');
    await dialog.getByRole('button', { name: 'Install', exact: true }).click();
    await expect(page.getByText('LuckPerms-5.5.0.jar').first()).toBeVisible();
    expect(api.callsTo('POST', `${SERVER_API}/minecraft-plugins/install`)[0].body).toEqual({
        provider: 'modrinth',
        plugin_id: 'luckperms',
        version_id: 'v5',
    });

    await page.getByRole('tab', { name: 'Installed' }).click();
    // Files nobody installed through the panel are listed too, private ones are marked.
    await expect(page.getByText('Network Core', { exact: true })).toBeVisible();
    await expect(page.getByText('Closed-Source', { exact: true })).toBeVisible();
    expect(api.callsTo('POST', `${SERVER_API}/minecraft-plugins/installed/check`)).toHaveLength(1);
    await page.getByRole('button', { name: /5\.5\.0/ }).click();
    await expect
        .poll(() => api.callsTo('POST', `${SERVER_API}/minecraft-plugins/installed/7/update`).map((call) => call.body))
        .toEqual([{ version_id: 'v5' }]);
});

test('installs the selected datapacks into the chosen world', async ({ page, api, signIn }) => {
    await signIn();
    mockServer(api, { plugins: true, datapacks: true });
    await page.goto(`/server/${SERVER_SHORT}/minecraft-datapacks`);

    await page.getByRole('button', { name: /Graves/ }).click();
    await page.getByRole('button', { name: /^Install/ }).click();
    await expect
        .poll(() => api.callsTo('POST', `${SERVER_API}/minecraft-datapacks/install`).map((call) => call.body))
        .toEqual([{ type: 'datapacks', version: '1.21', world: 'world', packs: { Survival: ['graves'] } }]);
});

test('hides the tools on servers they are not made for', async ({ page, api, signIn }) => {
    await signIn();
    mockServer(api, { plugins: false, datapacks: false });
    await page.goto(`/server/${SERVER_SHORT}/files`);
    await expect(page.locator(`a[href="/server/${SERVER_SHORT}/files"]`).first()).toBeVisible();
    await expect(page.locator(`a[href="/server/${SERVER_SHORT}/minecraft-plugins"]`)).toHaveCount(0);

    await page.goto(`/server/${SERVER_SHORT}/minecraft-plugins`);
    await expect.poll(() => api.callsTo('GET', SERVER_API).length).toBeGreaterThan(0);
    expect(api.callsTo('GET', `${SERVER_API}/minecraft-plugins/search`)).toHaveLength(0);
});
