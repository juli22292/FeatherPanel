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

export const IP_BANNED_CODE = 'IP_BANNED';

export type IpBan = { reason: string | null; expiresAt: string | null };

let current: IpBan | null = null;
const listeners = new Set<() => void>();

/** Called by the API client when the backend refuses this visitor's IP address. */
export function reportIpBan(data: unknown): void {
    if (current) return;
    const details = (data ?? {}) as { reason?: unknown; expires_at?: unknown };
    current = {
        reason: typeof details.reason === 'string' && details.reason !== '' ? details.reason : null,
        expiresAt: typeof details.expires_at === 'string' && details.expires_at !== '' ? details.expires_at : null,
    };
    listeners.forEach((listener) => listener());
}

export function getIpBan(): IpBan | null {
    return current;
}

export function subscribeIpBan(listener: () => void): () => void {
    listeners.add(listener);
    return () => {
        listeners.delete(listener);
    };
}
