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

import { Blocks, Boxes, Layers, PackagePlus, Puzzle, Users, WandSparkles, type LucideIcon } from 'lucide-react';

/** The built-in Minecraft tools, in the order they appear in the menus. */
export type MinecraftTool = 'plugins' | 'mods' | 'modpacks' | 'versions' | 'players' | 'utils' | 'datapacks';

export interface MinecraftToolPage {
    tool: MinecraftTool;
    /** Section on the server: /server/<id>/<slug>. */
    slug: string;
    adminSlug: string;
    icon: LucideIcon;
    /** Translation keys. */
    label: string;
    adminLabel: string;
    adminDescription: string;
}

const page = (
    tool: MinecraftTool,
    key: string,
    icon: LucideIcon,
    adminSlug = `minecraft-${tool}`,
): MinecraftToolPage => ({
    tool,
    slug: `minecraft-${tool}`,
    adminSlug,
    icon,
    label: `navigation.items.minecraft${key}`,
    adminLabel: `navigation.items.minecraft${key}Settings`,
    adminDescription: `navigation.descriptions.admin-${adminSlug}`,
});

export const MINECRAFT_TOOL_PAGES: MinecraftToolPage[] = [
    page('players', 'Players', Users),
    page('versions', 'Versions', Layers),
    page('plugins', 'Plugins', Blocks, 'minecraft-plugin-manager'),
    page('mods', 'Mods', Puzzle),
    page('modpacks', 'Modpacks', Boxes),
    page('datapacks', 'Datapacks', PackagePlus),
    page('utils', 'Utils', WandSparkles),
];

export const minecraftToolPage = (tool: MinecraftTool): MinecraftToolPage =>
    MINECRAFT_TOOL_PAGES.find((item) => item.tool === tool) as MinecraftToolPage;

const NAMES: Record<string, string> = {
    modrinth: 'Modrinth',
    hangar: 'Hangar',
    spigotmc: 'SpigotMC',
    curseforge: 'CurseForge',
    polymart: 'Polymart',
    ftb: 'Feed The Beast',
    neoforge: 'NeoForge',
};

/** Name of a download source. */
export function pluginSourceName(source: string): string {
    return NAMES[source] ?? source;
}

/** Name of a server software or mod loader. */
export function softwareName(software: string): string {
    return NAMES[software] ?? software.charAt(0).toUpperCase() + software.slice(1);
}

export const MOD_LOADERS = ['fabric', 'forge', 'neoforge', 'quilt'];
