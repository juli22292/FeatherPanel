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
        mods: { enabled: true, spell_mode: 'auto', spell_ids: [], providers: ['modrinth'] },
        modpacks: { enabled: true, spell_mode: 'auto', spell_ids: [], providers: ['modrinth', 'ftb'] },
        versions: { enabled: true, spell_mode: 'auto', spell_ids: [] },
        players: { enabled: true, spell_mode: 'auto', spell_ids: [] },
        utils: { enabled: true, spell_mode: 'auto', spell_ids: [] },
    },
    spells: [
        { id: 1, name: 'Paper', minecraft: true, modded: false },
        { id: 2, name: 'Rust', minecraft: false, modded: false },
        { id: 3, name: 'Fabric', minecraft: true, modded: true },
    ],
    providers: {
        plugins: ['modrinth', 'hangar', 'spigotmc', 'polymart', 'curseforge'],
        mods: ['modrinth', 'curseforge'],
        modpacks: ['modrinth', 'curseforge', 'ftb'],
    },
    curseforge_key_set: false,
    legacy_addons: ['minecraftpluginmanger'],
};

function mockServer(api: MockApi, tools: Record<string, boolean>) {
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

const ALL = { plugins: true, datapacks: true, mods: true, modpacks: true, versions: true, players: true, utils: true };
const item = (slot: number, id: string, count = 1, name: string | null = null, enchantments = {}) => ({
    slot,
    id: `minecraft:${id}`,
    count,
    name,
    damage: 0,
    enchantments,
});

test('every tool has its own settings page', async ({ page, api, signIn }) => {
    await signIn();
    api.get('/api/admin/minecraft-tools', ok(adminSettings));
    await page.goto('/admin/minecraft-modpacks');
    await expect(page.getByRole('checkbox', { name: 'Feed The Beast' })).toBeChecked();
    for (const tool of ['players', 'versions', 'plugin-manager', 'mods', 'modpacks', 'datapacks', 'utils']) {
        await expect(page.locator(`a[href="/admin/minecraft-${tool}"]`).first()).toBeVisible();
    }
    await page.goto('/admin/minecraft-mods');
    await expect(page.getByText(/detects as mod servers .*: 1\./)).toBeVisible();
    await page.goto('/admin/minecraft-players');
    await expect(page.getByRole('switch', { name: 'Turned on' })).toBeChecked();
    await expect(page.getByRole('checkbox')).toHaveCount(0);
});

test('player manager shows players, their inventory and bans them', async ({ page, api, signIn }) => {
    await signIn();
    mockServer(api, ALL);
    const player = (uuid: string, name: string, state = {}) => ({
        uuid,
        name,
        online: false,
        op: false,
        whitelisted: false,
        banned: false,
        ban_reason: null,
        last_seen: 1766400000,
        ...state,
    });
    const alex = '11111111-1111-4111-8111-111111111111';
    api.get(
        `${SERVER_API}/minecraft-players`,
        ok({
            players: [
                player(alex, 'Alex', { online: true, op: true, whitelisted: true }),
                player('22222222-2222-4222-8222-222222222222', 'Steve'),
                player('33333333-3333-4333-8333-333333333333', 'Griefer', { banned: true, ban_reason: 'Griefing' }),
            ],
            total: 3,
            banned_ips: [{ ip: '203.0.113.7', reason: 'Spam' }],
            whitelist: false,
            running: true,
            online: 1,
            max_players: 20,
            proxy: false,
        }),
    )
        .get(
            `${SERVER_API}/minecraft-players/details`,
            ok({
                world: 'world',
                worlds: ['world', 'creative'],
                data: {
                    health: 17.5,
                    food: 14,
                    level: 31,
                    level_progress: 0.4,
                    gamemode: 'survival',
                    position: [120.5, 64, -33.2],
                    dimension: 'minecraft:the_nether',
                    first_played: 1760000000,
                    last_played: 1766400000,
                    inventory: [
                        item(0, 'diamond_sword', 1, 'Excalibur', { 'minecraft:sharpness': 5 }),
                        item(9, 'stone', 64),
                    ],
                    equipment: { head: item(0, 'diamond_helmet') },
                    ender_chest: [item(3, 'emerald', 12)],
                },
                statistics: {
                    playtime_seconds: 90000,
                    deaths: 4,
                    mob_kills: 310,
                    player_kills: 2,
                    jumps: 5400,
                    distance_meters: 42000,
                    blocks_mined: 12345,
                    items_crafted: 678,
                },
                advancements: [{ id: 'minecraft:story/mine_stone', done: true, date: '2026-01-02 10:00:00 +0000' }],
            }),
        )
        .post(`${SERVER_API}/minecraft-players/action`, ok({ live: true }));
    await page.goto(`/server/${SERVER_SHORT}/minecraft-players`);

    await page.getByRole('button', { name: /^Alex/ }).click();
    const details = page.getByRole('dialog');
    await expect(details.getByText('17.5 / 20')).toBeVisible();
    await details.getByRole('tab', { name: 'Inventory' }).click();
    await expect(details.getByRole('img', { name: /Excalibur, Diamond sword, Sharpness 5/ })).toBeVisible();
    await page.keyboard.press('Escape');

    await page.getByRole('button', { name: 'Actions for Steve' }).click();
    await page.getByRole('menuitem', { name: 'Ban' }).click();
    await page.getByLabel('Reason (optional)').fill('Too loud');
    await page.getByRole('button', { name: 'Confirm' }).click();
    await expect
        .poll(() => api.callsTo('POST', `${SERVER_API}/minecraft-players/action`).map((call) => call.body))
        .toEqual([{ action: 'ban', name: 'Steve', text: 'Too loud' }]);
});

test('version manager installs another version', async ({ page, api, signIn }) => {
    await signIn();
    mockServer(api, ALL);
    api.get(
        `${SERVER_API}/minecraft-versions`,
        ok({
            software: [
                'paper',
                'purpur',
                'folia',
                'spigot',
                'vanilla',
                'fabric',
                'quilt',
                'neoforge',
                'forge',
                'velocity',
            ],
            needs_reinstall: ['spigot', 'quilt', 'neoforge', 'forge'],
            current: { software: 'paper', minecraft: '1.21.8' },
            jar: 'server.jar',
            jars: [
                { name: 'server.jar', size: 52000000, modified: null, active: true },
                { name: 'server-previous.jar', size: 51000000, modified: null, active: false },
            ],
            previous_jar: 'server-previous.jar',
            job: null,
            history: [
                {
                    id: 1,
                    kind: 'version',
                    software: 'paper',
                    name: 'paper',
                    version: '1.21.8',
                    build: '60',
                    status: 'installed',
                    error: null,
                    created_at: '2026-01-02 10:00:00',
                },
            ],
        }),
    )
        .get(`${SERVER_API}/minecraft-versions/list`, (request) =>
            new URL(request.url()).searchParams.get('version')
                ? ok({
                      builds: [
                          { id: '130', name: '#130', channel: 'beta', date: null, changes: [] },
                          { id: '129', name: '#129', channel: 'release', date: null, changes: ['Fix a crash'] },
                      ],
                      java: 21,
                  })
                : ok({ versions: ['1.21.11', '1.21.8'] }),
        )
        .post(
            `${SERVER_API}/minecraft-versions/install`,
            ok({ running: false, java: { java: 21, image: null, ready: true } }),
        );
    await page.goto(`/server/${SERVER_SHORT}/minecraft-versions`);

    await page.getByRole('radio', { name: /Purpur/ }).click();
    // The newest finished build is picked, not the preview.
    await expect(page.getByText('Fix a crash')).toBeVisible();
    await page.getByRole('button', { name: 'Install version' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Install version' }).click();
    await expect
        .poll(() => api.callsTo('POST', `${SERVER_API}/minecraft-versions/install`).map((call) => call.body))
        .toEqual([{ software: 'purpur', version: '1.21.11', build: '129' }]);
});

const project = {
    id: 'AABB',
    name: 'Fabulously Optimized',
    short_description: 'Beautiful graphics, speedy performance and familiar features',
    url: 'https://modrinth.com/modpack/fabulously-optimized',
    icon_url: null,
    downloads: 8300000,
    updated_at: '2026-01-02T10:00:00Z',
};
const versions = [
    { id: 'v2', name: '2.0', game_versions: ['1.21.8'], loaders: ['fabric'], channel: 'release', date: null },
];

test('modpack manager installs a modpack', async ({ page, api, signIn }) => {
    await signIn();
    mockServer(api, ALL);
    const install = {
        id: 4,
        source: 'modrinth',
        project_id: 'CC',
        version_id: 'v1',
        name: 'Old pack',
        version_name: '1.0',
        minecraft: '1.21.4',
        loader: 'fabric',
        status: 'installed',
        error: null,
        files: 80,
        skipped: [],
        created_at: '2026-01-02 10:00:00',
    };
    api.get(
        `${SERVER_API}/minecraft-modpacks`,
        ok({
            sources: ['modrinth', 'ftb'],
            minecraft_versions: ['1.21.8'],
            job: null,
            installed: { ...install, update: { id: 'v9', name: '1.1' } },
            history: [install],
        }),
    )
        .get(
            `${SERVER_API}/minecraft-modpacks/search`,
            ok({ projects: [project], pagination: { current_page: 1, per_page: 24, total: 1, total_pages: 1 } }),
        )
        .get(`${SERVER_API}/minecraft-modpacks/versions`, ok({ versions }))
        .post(
            `${SERVER_API}/minecraft-modpacks/install`,
            ok({ java: { java: 21, image: null, ready: true }, files: 90, skipped: [] }),
        );
    await page.goto(`/server/${SERVER_SHORT}/minecraft-modpacks`);

    await page.getByRole('button', { name: 'Install', exact: true }).click();
    await page.getByRole('dialog').getByRole('checkbox').click();
    await expect(page.getByText('All files are deleted, including your worlds.', { exact: false })).toBeVisible();
    await page.getByRole('button', { name: 'Install modpack' }).click();
    await expect
        .poll(() => api.callsTo('POST', `${SERVER_API}/minecraft-modpacks/install`).map((call) => call.body))
        .toEqual([{ source: 'modrinth', project_id: 'AABB', version_id: 'v2', delete_files: true }]);
    await expect(page.getByRole('button', { name: 'Update to 1.1' })).toBeVisible();
});

test('mod manager lists, switches off and installs mods', async ({ page, api, signIn }) => {
    await signIn();
    mockServer(api, ALL);
    const mod = {
        file: 'sodium.jar',
        enabled: true,
        size: 1200000,
        name: 'Sodium',
        source: 'modrinth',
        project_id: 'SS',
        version_name: '0.6',
        icon_url: null,
        url: 'https://modrinth.com/mod/sodium',
        status: 'known',
        update: { version_id: 'v7', version_name: '0.7' },
    };
    const own = {
        ...mod,
        file: 'own.jar',
        name: null,
        source: null,
        project_id: null,
        url: null,
        status: 'closed',
        update: null,
    };
    api.get(
        `${SERVER_API}/minecraft-mods/options`,
        ok({
            sources: ['modrinth'],
            minecraft_versions: ['1.21.8'],
            loader: 'fabric',
            software: 'fabric',
            minecraft: '1.21.8',
        }),
    )
        .get(
            `${SERVER_API}/minecraft-mods/installed`,
            ok({ mods: [mod, own], software: 'fabric', minecraft: '1.21.8' }),
        )
        .get(
            `${SERVER_API}/minecraft-mods/search`,
            ok({ projects: [project], pagination: { current_page: 1, per_page: 24, total: 1, total_pages: 1 } }),
        )
        .get(`${SERVER_API}/minecraft-mods/versions`, ok({ versions }))
        .post(`${SERVER_API}/minecraft-mods/toggle`, ok({ file: 'sodium.jar.disabled' }))
        .post(`${SERVER_API}/minecraft-mods/install`, ok({ files: ['a.jar', 'b.jar'] }));
    await page.goto(`/server/${SERVER_SHORT}/minecraft-mods`);

    await expect(page.getByText('Closed-Source', { exact: true })).toBeVisible();
    await page.getByRole('switch', { name: 'Turn Sodium on or off' }).click();
    await expect(page.getByText('Turned off', { exact: true })).toBeVisible();

    await page.getByRole('tab', { name: 'Browse' }).click();
    // The filters start with what the server runs.
    await expect(page.getByRole('combobox', { name: 'Mod loader' })).toHaveValue('fabric');
    await page.getByRole('button', { name: 'Install', exact: true }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Install', exact: true }).click();
    await expect
        .poll(() => api.callsTo('POST', `${SERVER_API}/minecraft-mods/install`).map((call) => call.body))
        .toEqual([{ source: 'modrinth', project_id: 'AABB', version_id: 'v2', dependencies: true }]);
});

test('minecraft utilities design texts and save the server list message', async ({ page, api, signIn }) => {
    await signIn();
    mockServer(api, ALL);
    api.get(
        `${SERVER_API}/minecraft-utils`,
        ok({
            motd: '§aHello\n§x§5§5§F§F§F§FWorld',
            max_players: 20,
            has_properties: true,
            has_icon: false,
            main_world: 'world',
            worlds: [{ name: 'world' }, { name: 'world_nether' }],
            running: false,
            ports: [25565, 8192],
        }),
    )
        .get(
            `${SERVER_API}/minecraft-utils/placeholders`,
            ok({
                expansions: [
                    {
                        name: 'Player',
                        url: null,
                        download: 'Player',
                        placeholders: [{ placeholder: '%player_name%', description: 'Name of the player' }],
                    },
                ],
            }),
        )
        .post(`${SERVER_API}/minecraft-utils/motd`, ok({ running: false }))
        .post(`${SERVER_API}/minecraft-utils/world`, ok({ running: false }))
        .post(`${SERVER_API}/minecraft-utils/vote`, ok({ protocol: 'v2' }));
    await page.goto(`/server/${SERVER_SHORT}/minecraft-utils`);

    await page.getByLabel('Your text').fill('Hi');
    await expect(page.getByText('<gradient:#55FFFF:#5555FF>Hi</gradient>')).toBeVisible();
    await expect(page.getByText('&#55FFFFH&#5555FFi')).toBeVisible();

    await page.getByRole('tab', { name: 'Server list' }).click();
    await expect(page.getByLabel('Line 2', { exact: true })).toHaveValue('&#55FFFFWorld');
    await page.getByLabel('Line 1', { exact: true }).fill('&lNew');
    await page.getByRole('button', { name: 'Save changes' }).click();
    await expect
        .poll(() => api.callsTo('POST', `${SERVER_API}/minecraft-utils/motd`).map((call) => call.body))
        .toEqual([{ motd: '§lNew\n§x§5§5§F§F§F§FWorld' }]);

    await page.getByRole('tab', { name: 'Worlds' }).click();
    await page.getByRole('button', { name: 'New world' }).click();
    await page.getByLabel('Name', { exact: true }).fill('fresh');
    await page.getByRole('button', { name: 'Create', exact: true }).click();
    await expect
        .poll(() => api.callsTo('POST', `${SERVER_API}/minecraft-utils/world`).map((call) => call.body))
        .toEqual([{ name: 'fresh', create: true, seed: '', type: 'minecraft:normal' }]);

    await page.getByRole('tab', { name: 'Placeholders' }).click();
    await page.getByPlaceholder('Search placeholders').fill('player_name');
    await expect(page.getByText('%player_name%')).toBeVisible();

    await page.getByRole('tab', { name: 'Vote test' }).click();
    await page.getByLabel('Player name').fill('Steve');
    await page.getByRole('button', { name: 'Send vote' }).click();
    await expect
        .poll(() => api.callsTo('POST', `${SERVER_API}/minecraft-utils/vote`).map((call) => call.body))
        .toEqual([{ protocol: 'v2', port: 8192, player: 'Steve', service: '', key: '' }]);
});
