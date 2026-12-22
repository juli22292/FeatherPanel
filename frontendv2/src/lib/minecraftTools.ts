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

/** Names of the plugin sites (brand names, not translated). */
export const PLUGIN_SOURCE_NAMES: Record<string, string> = {
    modrinth: 'Modrinth',
    hangar: 'Hangar',
    spigotmc: 'SpigotMC',
    curseforge: 'CurseForge',
    polymart: 'Polymart',
};

export function pluginSourceName(source: string): string {
    return PLUGIN_SOURCE_NAMES[source] ?? source;
}
