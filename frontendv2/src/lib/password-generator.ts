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

// No look-alikes (I, O, l, 0, 1); the symbols are safe to paste anywhere.
const GROUPS = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!@#%*-_'];
const ALL = GROUPS.join('');

const DEFAULT_LENGTH = 20;
/** Longest password the panel accepts. */
const MAX_LENGTH = 255;

/** Unbiased random integer in [0, max). */
function randomInt(max: number): number {
    const limit = Math.floor(0x100000000 / max) * max;
    const buffer = new Uint32Array(1);
    do {
        crypto.getRandomValues(buffer);
    } while (buffer[0] >= limit);
    return buffer[0] % max;
}

const pick = (chars: string) => chars[randomInt(chars.length)];

/**
 * Random password that meets every rule of the security center policy: it always holds an uppercase
 * letter, a lowercase letter, a number and a symbol, and is at least `minLength` long.
 */
export function generatePassword(minLength = 0): string {
    const length = Math.min(MAX_LENGTH, Math.max(DEFAULT_LENGTH, Math.floor(minLength) || 0));
    const chars = GROUPS.map(pick);
    while (chars.length < length) chars.push(pick(ALL));
    for (let i = chars.length - 1; i > 0; i--) {
        const j = randomInt(i + 1);
        [chars[i], chars[j]] = [chars[j], chars[i]];
    }
    return chars.join('');
}
